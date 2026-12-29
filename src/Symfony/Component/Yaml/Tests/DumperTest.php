<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Yaml\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Dumper;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

class DumperTest extends TestCase
{
    protected $parser;
    protected $dumper;
    protected $path;

    protected $array = [
        '' => 'bar',
        'foo' => '#bar',
        'foo\'bar' => [],
        'bar' => [1, 'foo', ['a' => 'A']],
        'foobar' => [
            'foo' => 'bar',
            'bar' => [1, 'foo'],
            'foobar' => [
                'foo' => 'bar',
                'bar' => [1, 'foo'],
            ],
        ],
    ];

    protected function setUp(): void
    {
        $this->parser = new Parser();
        $this->dumper = new Dumper();
        $this->path = __DIR__.'/Fixtures';
    }

    protected function tearDown(): void
    {
        $this->parser = null;
        $this->dumper = null;
        $this->path = null;
        $this->array = null;
    }

    public function testIndentationInConstructor()
    {
        $dumper = new Dumper(7);
        $expected = <<<'EOF'
            '': bar
            foo: '#bar'
            "foo'bar": {}
            bar:
                   - 1
                   - foo
                   -
                          a: A
            foobar:
                   foo: bar
                   bar:
                          - 1
                          - foo
                   foobar:
                          foo: bar
                          bar:
                                 - 1
                                 - foo

            EOF;
        $this->assertSame($expected, $dumper->dump($this->array, 4, 0));
        $this->assertSameData($this->array, $this->parser->parse($expected));
    }

    public function testSpecifications()
    {
        $files = $this->parser->parse(file_get_contents($this->path.'/index.yml'));
        foreach ($files as $file) {
            $yamls = file_get_contents($this->path.'/'.$file.'.yml');

            // split YAMLs documents
            foreach (preg_split('/^---( %YAML\:1\.0)?/m', $yamls) as $yaml) {
                if (!$yaml) {
                    continue;
                }

                $test = $this->parser->parse($yaml);
                if ($test['dump_skip'] ?? false) {
                    continue;
                }

                if ($test['todo'] ?? false) {
                    // TODO
                    continue;
                }

                $expected = eval('return '.trim($test['php']).';');
                $this->assertSame($expected, $this->parser->parse($this->dumper->dump($expected, 10)), $test['test']);
            }
        }
    }

    public function testDumpSimpleHashesInSequences()
    {
        $data = ['servers' => [['url' => 'http://example.com']]];
        $expected = "servers:\n    -\n        url: 'http://example.com'\n";
        $this->assertSame($expected, $this->dumper->dump($data, 3));
        $this->assertSameData($data, $this->parser->parse($expected));

        $expected = "servers:\n    - url: 'http://example.com'\n";
        $this->assertSame($expected, $this->dumper->dump($data, 3, 0, Yaml::DUMP_COMPACT_NESTED_MAPPING));
        $this->assertSameData($data, $this->parser->parse($expected));

        $data = ['servers' => [['url' => 'http://example.com', 'port' => 80]]];
        $expected = "servers:\n    -\n        url: 'http://example.com'\n        port: 80\n";
        $this->assertSame($expected, $this->dumper->dump($data, 3));
        $this->assertSameData($data, $this->parser->parse($expected));

        $expected = "servers:\n    - url: 'http://example.com'\n      port: 80\n";
        $this->assertSame($expected, $this->dumper->dump($data, 3, 0, Yaml::DUMP_COMPACT_NESTED_MAPPING));
        $this->assertSameData($data, $this->parser->parse($expected));
    }

    public function testInlineLevel()
    {
        $expected = <<<'EOF'
            { '': bar, foo: '#bar', "foo'bar": {}, bar: [1, foo, { a: A }], foobar: { foo: bar, bar: [1, foo], foobar: { foo: bar, bar: [1, foo] } } }
            EOF;
        $this->assertSame($expected, $this->dumper->dump($this->array, -10), '->dump() takes an inline level argument');
        $this->assertSame($expected, $this->dumper->dump($this->array, 0), '->dump() takes an inline level argument');
        $this->assertSameData($this->array, $this->parser->parse($expected));

        $expected = <<<'EOF'
            '': bar
            foo: '#bar'
            "foo'bar": {}
            bar: [1, foo, { a: A }]
            foobar: { foo: bar, bar: [1, foo], foobar: { foo: bar, bar: [1, foo] } }

            EOF;
        $this->assertSame($expected, $this->dumper->dump($this->array, 1), '->dump() takes an inline level argument');
        $this->assertSameData($this->array, $this->parser->parse($expected));

        $expected = <<<'EOF'
            '': bar
            foo: '#bar'
            "foo'bar": {}
            bar:
                - 1
                - foo
                - { a: A }
            foobar:
                foo: bar
                bar: [1, foo]
                foobar: { foo: bar, bar: [1, foo] }

            EOF;
        $this->assertSame($expected, $this->dumper->dump($this->array, 2), '->dump() takes an inline level argument');
        $this->assertSameData($this->array, $this->parser->parse($expected));

        $expected = <<<'EOF'
            '': bar
            foo: '#bar'
            "foo'bar": {}
            bar:
                - 1
                - foo
                -
                    a: A
            foobar:
                foo: bar
                bar:
                    - 1
                    - foo
                foobar:
                    foo: bar
                    bar: [1, foo]

            EOF;
        $this->assertSame($expected, $this->dumper->dump($this->array, 3), '->dump() takes an inline level argument');
        $this->assertSameData($this->array, $this->parser->parse($expected));

        $expected = <<<'EOF'
            '': bar
            foo: '#bar'
            "foo'bar": {}
            bar:
                - 1
                - foo
                -
                    a: A
            foobar:
                foo: bar
                bar:
                    - 1
                    - foo
                foobar:
                    foo: bar
                    bar:
                        - 1
                        - foo

            EOF;
        $this->assertSame($expected, $this->dumper->dump($this->array, 4), '->dump() takes an inline level argument');
        $this->assertSame($expected, $this->dumper->dump($this->array, 10), '->dump() takes an inline level argument');
        $this->assertSameData($this->array, $this->parser->parse($expected));
    }

    public function testObjectSupportEnabled()
    {
        $dump = $this->dumper->dump(['foo' => new A(), 'bar' => 1], 0, 0, Yaml::DUMP_OBJECT);

        $this->assertSame('{ foo: !php/object \'O:30:"Symfony\Component\Yaml\Tests\A":1:{s:1:"a";s:3:"foo";}\', bar: 1 }', $dump, '->dump() is able to dump objects');
    }

    public function testObjectSupportDisabledButNoExceptions()
    {
        $dump = $this->dumper->dump(['foo' => new A(), 'bar' => 1]);

        $this->assertSame('{ foo: null, bar: 1 }', $dump, '->dump() does not dump objects when disabled');
    }

    public function testObjectSupportDisabledWithExceptions()
    {
        $this->expectException(DumpException::class);
        $this->dumper->dump(['foo' => new A(), 'bar' => 1], 0, 0, Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE);
    }

    public function testDumpWithMultipleNullFlagsFormatsThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The Yaml::DUMP_NULL_AS_EMPTY and Yaml::DUMP_NULL_AS_TILDE flags cannot be used together.');

        $this->dumper->dump(['foo' => 'bar'], 0, 0, Yaml::DUMP_NULL_AS_EMPTY | Yaml::DUMP_NULL_AS_TILDE);
    }

    public function testDumpNullAsEmptyInExpandedMapping()
    {
        $expected = "qux:\n    foo: bar\n    baz: \n";

        $this->assertSame($expected, $this->dumper->dump(['qux' => ['foo' => 'bar', 'baz' => null]], 2, flags: Yaml::DUMP_NULL_AS_EMPTY));
    }

    public function testDumpNullAsEmptyWithObject()
    {
        $class = new \stdClass();
        $class->foo = 'bar';
        $class->baz = null;

        $this->assertSame("foo: bar\nbaz: \n", $this->dumper->dump($class, 2, flags: Yaml::DUMP_NULL_AS_EMPTY | Yaml::DUMP_OBJECT_AS_MAP));
    }

    public function testDumpNullAsEmptyDumpsWhenInInlineMapping()
    {
        $expected = "foo: \nqux: { foo: bar, baz:  }\n";

        $this->assertSame($expected, $this->dumper->dump(['foo' => null, 'qux' => ['foo' => 'bar', 'baz' => null]], 1, flags: Yaml::DUMP_NULL_AS_EMPTY));
    }

    public function testDumpNullAsEmptyDumpsNestedMaps()
    {
        $expected = "foo: \nqux:\n    foo: bar\n    baz: \n";

        $this->assertSame($expected, $this->dumper->dump(['foo' => null, 'qux' => ['foo' => 'bar', 'baz' => null]], 10, flags: Yaml::DUMP_NULL_AS_EMPTY));
    }

    public function testDumpNullAsEmptyInExpandedSequence()
    {
        $expected = "qux:\n    - foo\n    - \n    - bar\n";

        $this->assertSame($expected, $this->dumper->dump(['qux' => ['foo', null, 'bar']], 2, flags: Yaml::DUMP_NULL_AS_EMPTY));
    }

    public function testDumpNullAsEmptyWhenInInlineSequence()
    {
        $expected = "foo: \nqux: [foo, null, bar]\n";

        $this->assertSame($expected, $this->dumper->dump(['foo' => null, 'qux' => ['foo', null, 'bar']], 1, flags: Yaml::DUMP_NULL_AS_EMPTY));
    }

    public function testDumpNullAsEmptyKeepsTrailingNullInInlineSequence()
    {
        $data = ['foo' => [null], 'bar' => ['foo', null], 'baz' => [null, 'foo', null]];
        $expected = "foo: [null]\nbar: [foo, null]\nbaz: [null, foo, null]\n";

        $this->assertSame($expected, $yaml = $this->dumper->dump($data, 1, 0, Yaml::DUMP_NULL_AS_EMPTY));
        $this->assertSame($data, $this->parser->parse($yaml));
    }

    public function testDumpNullAsEmptyAtRoot()
    {
        $this->assertSame('null', $this->dumper->dump(null, 2, flags: Yaml::DUMP_NULL_AS_EMPTY));
    }

    #[DataProvider('getEscapeSequences')]
    public function testEscapedEscapeSequencesInQuotedScalar($input, $expected)
    {
        $this->assertSame($expected, $this->dumper->dump($input));
        $this->assertSameData($input, $this->parser->parse($expected));
    }

    public static function getEscapeSequences()
    {
        return [
            'empty string' => ['', "''"],
            'null' => ["\x0", '"\\0"'],
            'bell' => ["\x7", '"\\a"'],
            'backspace' => ["\x8", '"\\b"'],
            'horizontal-tab' => ["\t", '"\\t"'],
            'line-feed' => ["\n", '"\\n"'],
            'vertical-tab' => ["\v", '"\\v"'],
            'form-feed' => ["\xC", '"\\f"'],
            'carriage-return' => ["\r", '"\\r"'],
            'escape' => ["\x1B", '"\\e"'],
            'space' => [' ', "' '"],
            'double-quote' => ['"', "'\"'"],
            'slash' => ['/', '/'],
            'backslash' => ['\\', '\\'],
            'del' => ["\x7f", '"\x7f"'],
            'next-line' => ["\xC2\x85", '"\\N"'],
            'non-breaking-space' => ["\xc2\xa0", '"\\_"'],
            'line-separator' => ["\xE2\x80\xA8", '"\\L"'],
            'paragraph-separator' => ["\xE2\x80\xA9", '"\\P"'],
            'colon' => [':', "':'"],
            'byte-order-mark' => ["\u{FEFF}foo", "'\u{FEFF}foo'"],
        ];
    }

    public function testBinaryDataIsDumpedBase64Encoded()
    {
        $binaryData = file_get_contents(__DIR__.'/Fixtures/arrow.gif');
        $expected = '{ data: !!binary '.base64_encode($binaryData).' }';

        $this->assertSame($expected, $this->dumper->dump(['data' => $binaryData]));
    }

    public function testNonUtf8DataIsDumpedBase64Encoded()
    {
        // "für" (ISO-8859-1 encoded)
        $this->assertSame('!!binary ZsM/cg==', $this->dumper->dump("f\xc3\x3fr"));
    }

    #[DataProvider('objectAsMapProvider')]
    public function testDumpObjectAsMap($object, $expected)
    {
        $yaml = $this->dumper->dump($object, 0, 0, Yaml::DUMP_OBJECT_AS_MAP);

        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP));
    }

    public static function objectAsMapProvider()
    {
        $tests = [];

        $bar = new \stdClass();
        $bar->class = 'classBar';
        $bar->args = ['bar'];
        $zar = new \stdClass();
        $foo = new \stdClass();
        $foo->bar = $bar;
        $foo->zar = $zar;
        $object = new \stdClass();
        $object->foo = $foo;
        $tests['stdClass'] = [$object, $object];

        $arrayObject = new \ArrayObject();
        $arrayObject['foo'] = 'bar';
        $arrayObject['baz'] = 'foobar';
        $parsedArrayObject = new \stdClass();
        $parsedArrayObject->foo = 'bar';
        $parsedArrayObject->baz = 'foobar';
        $tests['ArrayObject'] = [$arrayObject, $parsedArrayObject];

        $a = new A();
        $tests['arbitrary-object'] = [$a, null];

        return $tests;
    }

    public function testDumpingArrayObjectInstancesRespectsInlineLevel()
    {
        $deep = new \ArrayObject(['deep1' => 'd', 'deep2' => 'e']);
        $inner = new \ArrayObject(['inner1' => 'b', 'inner2' => 'c', 'inner3' => $deep]);
        $outer = new \ArrayObject(['outer1' => 'a', 'outer2' => $inner]);

        $yaml = $this->dumper->dump($outer, 2, 0, Yaml::DUMP_OBJECT_AS_MAP);

        $expected = <<<YAML
            outer1: a
            outer2:
                inner1: b
                inner2: c
                inner3: { deep1: d, deep2: e }

            YAML;
        $this->assertSame($expected, $yaml);
    }

    public function testDumpingArrayObjectInstancesWithNumericKeysInlined()
    {
        $deep = new \ArrayObject(['d', 'e']);
        $inner = new \ArrayObject(['b', 'c', $deep]);
        $outer = new \ArrayObject(['a', $inner]);

        $yaml = $this->dumper->dump($outer, 0, 0, Yaml::DUMP_OBJECT_AS_MAP);
        $expected = <<<YAML
            { 0: a, 1: { 0: b, 1: c, 2: { 0: d, 1: e } } }
            YAML;
        $this->assertSame($expected, $yaml);
    }

    public function testDumpingArrayObjectInstancesWithNumericKeysRespectsInlineLevel()
    {
        $deep = new \ArrayObject(['d', 'e']);
        $inner = new \ArrayObject(['b', 'c', $deep]);
        $outer = new \ArrayObject(['a', $inner]);
        $yaml = $this->dumper->dump($outer, 2, 0, Yaml::DUMP_OBJECT_AS_MAP);
        $expected = <<<YAML
            0: a
            1:
                0: b
                1: c
                2: { 0: d, 1: e }

            YAML;
        $this->assertSame($expected, $yaml);
    }

    public function testDumpEmptyArrayObjectInstanceAsMap()
    {
        $this->assertSame('{}', $this->dumper->dump(new \ArrayObject(), 2, 0, Yaml::DUMP_OBJECT_AS_MAP));
    }

    public function testDumpEmptyStdClassInstanceAsMap()
    {
        $this->assertSame('{}', $this->dumper->dump(new \stdClass(), 2, 0, Yaml::DUMP_OBJECT_AS_MAP));
    }

    public function testDumpingStdClassInstancesRespectsInlineLevel()
    {
        $deep = new \stdClass();
        $deep->deep1 = 'd';
        $deep->deep2 = 'e';

        $inner = new \stdClass();
        $inner->inner1 = 'b';
        $inner->inner2 = 'c';
        $inner->inner3 = $deep;

        $outer = new \stdClass();
        $outer->outer1 = 'a';
        $outer->outer2 = $inner;

        $yaml = $this->dumper->dump($outer, 2, 0, Yaml::DUMP_OBJECT_AS_MAP);

        $expected = <<<YAML
            outer1: a
            outer2:
                inner1: b
                inner2: c
                inner3: { deep1: d, deep2: e }

            YAML;
        $this->assertSame($expected, $yaml);
        $this->assertSameData($outer, $this->parser->parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP));
    }

    public function testDumpingTaggedValueSequenceRespectsInlineLevel()
    {
        $data = [
            new TaggedValue('user', [
                'username' => 'jane',
            ]),
            new TaggedValue('names', [
                'john',
                'claire',
            ]),
        ];

        $yaml = $this->dumper->dump($data, 2);

        $expected = <<<YAML
            - !user
              username: jane
            - !names
              - john
              - claire

            YAML;
        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueTopLevelScalar()
    {
        $data = new TaggedValue('user', 'jane');

        $yaml = $this->dumper->dump($data);

        $expected = '!user jane';
        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueTopLevelAssocInline()
    {
        $data = new TaggedValue('user', ['name' => 'jane']);

        $yaml = $this->dumper->dump($data);

        $expected = '!user { name: jane }';
        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueTopLevelAssoc()
    {
        $data = new TaggedValue('user', ['name' => 'jane']);

        $expected = <<<'YAML'
            !user
            name: jane

            YAML;
        $yaml = $this->dumper->dump($data, 2);
        $this->assertSame($expected, $yaml);
    }

    public function testDumpingTaggedValueTopLevelMultiLine()
    {
        $data = new TaggedValue('text', "a\nb\n");
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame("!text |\n    a\n    b\n", $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueTopLevelEmptyArrayRoundTrip()
    {
        $data = new TaggedValue('list', []);

        $yaml = $this->dumper->dump($data, 2);

        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueSpecialCharsInTag()
    {
        // @todo Validate the tag name in the TaggedValue constructor.
        $data = new TaggedValue('a b @ c', 5);
        $expected = '!a b @ c 5';
        $this->assertSame($expected, $this->dumper->dump($data));
        // The data changes after a round trip, due to the illegal tag name.
        $data = new TaggedValue('a', 'b @ c 5');
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueSequenceWithInlinedTagValues()
    {
        $data = [
            new TaggedValue('user', [
                'username' => 'jane',
            ]),
            new TaggedValue('names', [
                'john',
                'claire',
            ]),
            new TaggedValue('number', 5),
        ];

        $yaml = $this->dumper->dump($data, 1);

        $expected = <<<YAML
            - !user { username: jane }
            - !names [john, claire]
            - !number 5

            YAML;
        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueMapRespectsInlineLevel()
    {
        $data = [
            'user1' => new TaggedValue('user', [
                'username' => 'jane',
            ]),
            'names1' => new TaggedValue('names', [
                'john',
                'claire',
            ]),
            'count' => new TaggedValue('number', 5),
        ];

        $yaml = $this->dumper->dump($data, 2);

        $expected = <<<YAML
            user1: !user
                username: jane
            names1: !names
                - john
                - claire
            count: !number 5

            YAML;
        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueMapWithInlinedTagValues()
    {
        $data = [
            'user1' => new TaggedValue('user', [
                'username' => 'jane',
            ]),
            'names1' => new TaggedValue('names', [
                'john',
                'claire',
            ]),
        ];

        $yaml = $this->dumper->dump($data, 1);

        $expected = <<<YAML
            user1: !user { username: jane }
            names1: !names [john, claire]

            YAML;
        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingNotInlinedScalarTaggedValue()
    {
        $data = [
            'user1' => new TaggedValue('user', 'jane'),
            'user2' => new TaggedValue('user', 'john'),
        ];
        $expected = <<<YAML
            user1: !user jane
            user2: !user john

            YAML;

        $this->assertSame($expected, $this->dumper->dump($data, 2));
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingNotInlinedNullTaggedValue()
    {
        $data = [
            'foo' => new TaggedValue('bar', null),
        ];
        $expected = <<<YAML
            foo: !bar null

            YAML;

        $this->assertSame($expected, $this->dumper->dump($data, 2));
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_CONSTANT));
    }

    public function testDumpingMultiLineStringAsScalarBlockTaggedValue()
    {
        $data = [
            'foo' => new TaggedValue('bar', "foo\nline with trailing spaces:\n  \nbar\ninteger like line:\n123456789\nempty line:\n\nbaz"),
        ];
        $expected = "foo: !bar |-\n".
            "    foo\n".
            "    line with trailing spaces:\n".
            "      \n".
            "    bar\n".
            "    integer like line:\n".
            "    123456789\n".
            "    empty line:\n".
            "\n".
            '    baz';

        $this->assertSame($expected, $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedMultiLineInList()
    {
        $data = [
            new TaggedValue('bar', "a\nb"),
        ];
        $expected = "- !bar |-\n    a\n    b";
        $this->assertSame($expected, $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedMultiLineTrailingNewlinesInMap()
    {
        $data = [
            'foo' => new TaggedValue('bar', "a\nb\n\n\n"),
        ];
        $expected = "foo: !bar |+\n    a\n    b\n\n\n";
        $this->assertSame($expected, $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));

        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedMultiLineTrailingNewlinesInList()
    {
        $data = [
            new TaggedValue('bar', "a\nb\n\n\n"),
        ];
        $expected = "- !bar |+\n    a\n    b\n\n\n";
        $this->assertSame($expected, $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));

        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingInlinedMultiLineIfRnBreakLineInTaggedValue()
    {
        $data = [
            'data' => [
                'foo' => new TaggedValue('bar', "foo\r\nline with trailing spaces:\n  \nbar\ninteger like line:\n123456789\nempty line:\n\nbaz"),
            ],
        ];
        $expected = <<<'YAML'
            data:
                foo: !bar "foo\r\nline with trailing spaces:\n  \nbar\ninteger like line:\n123456789\nempty line:\n\nbaz"

            YAML;
        $yml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $this->assertSame($expected, $yml);
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testTaggedMultiLineLiteralBlocksRoundTrip()
    {
        $data = [
            'strip' => new TaggedValue('my-tag', "one\ntwo"),
            'clip' => new TaggedValue('my-tag', "one\ntwo\n"),
            'keep' => new TaggedValue('my-tag', "one\ntwo\n\n"),
            'line break' => new TaggedValue('my-tag', "\n"),
            'list' => [
                new TaggedValue('my-tag', "one\ntwo"),
                new TaggedValue('my-tag', "one\ntwo\n"),
                new TaggedValue('my-tag', "one\ntwo\n\n"),
                new TaggedValue('my-tag', "one\ntwo"),
            ],
        ];
        $yaml = $this->dumper->dump($data, 4, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $expected = <<<YAML
            strip: !my-tag |-
                one
                two
            clip: !my-tag |
                one
                two
            keep: !my-tag |+
                one
                two

            'line break': !my-tag |+

            list:
                - !my-tag |-
                    one
                    two
                - !my-tag |
                    one
                    two
                - !my-tag |+
                    one
                    two

                - !my-tag |-
                    one
                    two
            YAML;

        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpingTaggedValueWithCarriageReturnAsQuotedString()
    {
        $data = [
            'foo' => new TaggedValue('bar', "a\rb\nc"),
            'baz' => [new TaggedValue('bar', "a\rb\nc")],
        ];
        $yaml = $this->dumper->dump($data, 3, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame("foo: !bar \"a\\rb\\nc\"\nbaz:\n    - !bar \"a\\rb\\nc\"\n", $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSame("!bar \"a\\rb\\nc\"\n", $this->dumper->dump(new TaggedValue('bar', "a\rb\nc"), 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    }

    public function testDumpMultiLineStringAsScalarBlock()
    {
        $data = [
            'data' => [
                'single_line' => 'foo bar baz',
                'multi_line' => "foo\nline with trailing spaces:\n  \nbar\ninteger like line:\n123456789\nempty line:\n\nbaz",
                'multi_line_with_carriage_return' => "foo\nbar\r\nbaz",
                'nested_inlined_multi_line_string' => [
                    'inlined_multi_line' => "foo\nbar\r\nempty line:\n\nbaz",
                ],
            ],
        ];
        $yml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $expected = str_replace("@\n", "\n", <<<'YAML'
            data:
                single_line: 'foo bar baz'
                multi_line: |-
                    foo
                    line with trailing spaces:
                      @
                    bar
                    integer like line:
                    123456789
                    empty line:

                    baz
                multi_line_with_carriage_return: "foo\nbar\r\nbaz"
                nested_inlined_multi_line_string: { inlined_multi_line: "foo\nbar\r\nempty line:\n\nbaz" }

            YAML
        );
        $this->assertSame($expected, $yml);
        $this->assertSame($data, $this->parser->parse($yml));
    }

    public function testDumpMultiLineStringAsScalarBlockWhenFirstLineHasLeadingSpace()
    {
        $data = [
            'data' => [
                'multi_line' => "    the first line has leading spaces\nThe second line does not.",
            ],
        ];

        $expected = "data:\n    multi_line: |4-\n            the first line has leading spaces\n        The second line does not.";

        $yml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $this->assertSame($expected, $yml);
        $this->assertSame($data, $this->parser->parse($yml));
    }

    public function testDumpMultiLineStringAsScalarBlockWhenFirstLineIsEmptyAndSecondLineHasLeadingSpace()
    {
        $data = [
            'data' => [
                'multi_line' => "\n    the second line has leading spaces\nThe third line does not.",
            ],
        ];

        $expected = "data:\n    multi_line: |4-\n\n            the second line has leading spaces\n        The third line does not.";

        $yml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $this->assertSame($expected, $yml);
        $this->assertSame($data, $this->parser->parse($yml));
    }

    public function testLiteralBlockWithLeadingAndInternalEmptyLines()
    {
        $data = ['script' => "\n\n  first\n\n0\n"];
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame("script: |4\n\n\n      first\n\n    0\n", $yaml);
        $this->assertSame($data, $this->parser->parse($yaml));
    }

    public function testDumpMultiLineStringAsScalarBlockWhenFirstLineHasOnlySpaces()
    {
        $data = [
            'data' => [
                'multi_line' => "    \nthe second line\nThe third line.",
            ],
        ];

        $expectedYml = "data:\n    multi_line: |4-\n            \n        the second line\n        The third line.";

        $yml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $this->assertSame($expectedYml, $yml);
        $this->assertSame($data, $this->parser->parse($yml));
    }

    #[DataProvider('provideMultiLineStringsWithLeadingSpacesOnlyLines')]
    public function testDumpMultiLineStringWithLeadingSpacesOnlyLines(string $value, int $indentation)
    {
        $data = ['value' => $value];
        $yml = (new Dumper($indentation))->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame($data, $this->parser->parse($yml));
    }

    public static function provideMultiLineStringsWithLeadingSpacesOnlyLines(): iterable
    {
        yield 'comment after one space' => [" \n# comment\ntext", 4];
        yield 'comment after several spaces' => ["    \n# comment\ntext", 4];
        yield 'empty line before spaces' => ["\n \n# comment\ntext", 4];
        yield 'several spaces-only lines' => [" \n   \n# comment\ntext", 4];
        yield 'ordinary text after spaces' => [" \ntext\nmore text", 4];
        yield 'only spaces and newlines' => [" \n  \n", 4];
        yield 'custom indentation' => [" \n# comment\ntext", 2];
    }

    public function testDumpSingleLineBreakAsMultiLineLiteralBlock()
    {
        $data = ['a' => "\n", 'b' => ['c' => "\n"], 'd' => ["\n"]];
        $yml = $this->dumper->dump($data, 3, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame("a: |+\n\nb:\n    c: |+\n\nd:\n    - |+\n\n", $yml);
        $this->assertSame($data, $this->parser->parse($yml));
    }

    public function testCarriageReturnFollowedByNewlineIsMaintainedWhenDumpingAsMultiLineLiteralBlock()
    {
        $data = ["a\r\nb\nc"];
        $expected = "- \"a\\r\\nb\\nc\"\n";
        $this->assertSame($expected, $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSame($data, $this->parser->parse($expected));
    }

    public function testCarriageReturnNotFollowedByNewlineIsPreservedWhenDumpingAsMultiLineLiteralBlock()
    {
        $data = [
            'parent' => [
                'foo' => "bar\n\rbaz: qux",
            ],
        ];
        $expected = <<<'YAML'
            parent:
                foo: "bar\n\rbaz: qux"

            YAML;
        $this->assertSame($expected, $this->dumper->dump($data, 4, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSame($data, $this->parser->parse($expected));
    }

    public function testLiteralBlockIsNotUsedForCharactersItCannotContain()
    {
        $data = [
            'nul' => "a\0b\nc",
            'bell' => "a\x07b\nc",
            'escape' => "a\x1b[31m\nb",
            'del' => "a\x7fb\nc",
            'next-line' => "a\xc2\x85b\nc",
            'line-separator' => "a\xe2\x80\xa8b\nc",
            'list' => ["a\x0bb\nc"],
            'tagged' => new TaggedValue('foo', "a\x0cb\nc"),
        ];
        $expected = <<<'YAML'
            nul: "a\0b\nc"
            bell: "a\ab\nc"
            escape: "a\e[31m\nb"
            del: "a\x7fb\nc"
            next-line: "a\Nb\nc"
            line-separator: "a\Lb\nc"
            list:
                - "a\vb\nc"
            tagged: !foo "a\fb\nc"

            YAML;
        $this->assertSame($expected, $this->dumper->dump($data, 4, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSameData($data, $this->parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS));

        $this->assertSame("!foo \"a\\bb\\nc\"\n", $this->dumper->dump(new TaggedValue('foo', "a\x08b\nc"), 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSame("k: !!binary /wpmb28=\n", $this->dumper->dump(['k' => "\xff\nfoo"], 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        $this->assertSame("a: |-\n    a\tb\n    c\xc2\xa0d", $this->dumper->dump(['a' => "a\tb\nc\xc2\xa0d"], 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    }

    public function testNoExtraTrailingNewlineWhenDumpingAsMultiLineLiteralBlock()
    {
        $data = [
            "a\nb",
            "c\nd",
        ];
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame("- |-\n    a\n    b\n- |-\n    c\n    d", $yaml);
        $this->assertSame($data, $this->parser->parse($yaml));
    }

    public function testDumpDocumentMarkersAsTopLevelStrings()
    {
        $this->assertSame('---', $this->parser->parse($this->dumper->dump('---')));
        $this->assertSame('...', $this->parser->parse($this->dumper->dump('...')));
    }

    public function testTopLevelMultiLineStringLiteral()
    {
        $data = "a\nb\n";
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        $this->assertSame('"a\nb\n"', $yaml);
        $this->assertSame($data, $this->parser->parse($yaml));
    }

    #[DataProvider('getTopLevelTaggedMultiLineLiteralBlockData')]
    public function testTopLevelTaggedMultiLineLiteralBlock(TaggedValue $data, string $expected)
    {
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function getTopLevelTaggedMultiLineLiteralBlockData(): iterable
    {
        yield 'clip' => [
            new TaggedValue('my-tag', "one\ntwo\n"),
            "!my-tag |\n    one\n    two\n",
        ];

        yield 'keep' => [
            new TaggedValue('my-tag', "one\ntwo\n\n"),
            "!my-tag |+\n    one\n    two\n\n",
        ];

        yield 'keep with 3 trailing newlines' => [
            new TaggedValue('my-tag', "one\ntwo\n\n\n"),
            "!my-tag |+\n    one\n    two\n\n\n",
        ];

        yield 'strip' => [
            new TaggedValue('my-tag', "one\ntwo"),
            "!my-tag |-\n    one\n    two",
        ];
    }

    public function testDumpTrailingNewlineInMultiLineLiteralBlocksForTaggedValues()
    {
        $data = [
            'clip 1' => new TaggedValue('my-tag', "one\ntwo\n"),
            'keep 1' => new TaggedValue('my-tag', "one\ntwo\n\n"),
            'keep 2' => new TaggedValue('my-tag', "one\ntwo\n\n\n"),
            'strip 1' => new TaggedValue('my-tag', "one\ntwo"),
        ];
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $expected = <<<YAML
            'clip 1': !my-tag |
                one
                two
            'keep 1': !my-tag |+
                one
                two

            'keep 2': !my-tag |+
                one
                two


            'strip 1': !my-tag |-
                one
                two
            YAML;

        $this->assertSame($expected, $yaml);
        $this->assertSameData($data, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testDumpTrailingNewlineInMultiLineLiteralBlocks()
    {
        $data = [
            'clip 1' => "one\ntwo\n",
            'clip 2' => "one\ntwo\n",
            'keep 1' => "one\ntwo\n",
            'keep 2' => "one\ntwo\n\n",
            'keep 3' => "one\ntwo\n\n\n",
            'strip 1' => "one\ntwo",
            'strip 2' => "one\ntwo",
        ];
        $yaml = $this->dumper->dump($data, 2, 0, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        $expected = <<<YAML
            'clip 1': |
                one
                two
            'clip 2': |
                one
                two
            'keep 1': |
                one
                two
            'keep 2': |+
                one
                two

            'keep 3': |+
                one
                two


            'strip 1': |-
                one
                two
            'strip 2': |-
                one
                two
            YAML;

        $this->assertSame($expected, $yaml);
        $this->assertSame($data, $this->parser->parse($yaml));
    }

    public function testZeroIndentationThrowsException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The indentation must be greater than zero');
        new Dumper(0);
    }

    public function testNegativeIndentationThrowsException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The indentation must be greater than zero');
        new Dumper(-4);
    }

    public function testDumpNullAsTilde()
    {
        $this->assertSame('{ foo: ~ }', $this->dumper->dump(['foo' => null], 0, 0, Yaml::DUMP_NULL_AS_TILDE));
    }

    public function testForceQuotesOnValuesPreservesBlockMappingKeys()
    {
        $data = [
            'title' => 'demo',
            'tagged' => new TaggedValue('foo', 'bar'),
            'notes' => "one\ntwo",
            'foo: bar' => 'baz',
        ];

        $expected = <<<'YAML'
            title: "demo"
            tagged: !foo "bar"
            notes: |-
                one
                two
            'foo: bar': "baz"

            YAML;

        $this->assertSame($expected, $this->dumper->dump($data, 2, 0, Yaml::DUMP_FORCE_DOUBLE_QUOTES_ON_VALUES | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    }

    #[DataProvider('getForceQuotesOnValuesData')]
    public function testCanForceQuotesOnValues(array $input, string $expected)
    {
        $this->assertSame($expected, $this->dumper->dump($input, 0, 0, Yaml::DUMP_FORCE_DOUBLE_QUOTES_ON_VALUES));
    }

    public static function getForceQuotesOnValuesData(): iterable
    {
        yield 'empty string' => [
            ['foo' => ''],
            '{ foo: \'\' }',
        ];

        yield 'double quote' => [
            ['foo' => '"'],
            '{ foo: "\"" }',
        ];

        yield 'single quote' => [
            ['foo' => "'"],
            '{ foo: "\'" }',
        ];

        yield 'line break' => [
            ['foo' => "line\nbreak"],
            '{ foo: "line\nbreak" }',
        ];

        yield 'tab character' => [
            ['foo' => "tab\tcharacter"],
            '{ foo: "tab\tcharacter" }',
        ];

        yield 'backslash' => [
            ['foo' => 'back\\slash'],
            '{ foo: "back\\\\slash" }',
        ];

        yield 'colon' => [
            ['foo' => 'colon: value'],
            '{ foo: "colon: value" }',
        ];

        yield 'dash' => [
            ['foo' => '- dash'],
            '{ foo: "- dash" }',
        ];

        yield 'numeric' => [
            ['foo' => 23],
            '{ foo: 23 }',
        ];

        yield 'boolean' => [
            ['foo' => true],
            '{ foo: true }',
        ];

        yield 'null' => [
            ['foo' => null],
            '{ foo: null }',
        ];

        yield 'nested' => [
            ['foo' => ['bar' => 'bat', 'baz' => 23]],
            '{ foo: { bar: "bat", baz: 23 } }',
        ];

        yield 'mix of values' => [
            ['foo' => 'bat', 'bar' => 23, 'baz' => true, 'qux' => "line\nbreak"],
            '{ foo: "bat", bar: 23, baz: true, qux: "line\nbreak" }',
        ];

        yield 'special YAML characters' => [
            ['foo' => 'colon: value', 'bar' => '- dash', 'baz' => '? question', 'qux' => '# hash'],
            '{ foo: "colon: value", bar: "- dash", baz: "? question", qux: "# hash" }',
        ];
    }

    #[DataProvider('getNumericKeyData')]
    public function testDumpInlineNumericKeyAsString(array $input, bool $inline, int $flags, string $expected)
    {
        $this->assertSame($expected, $this->dumper->dump($input, $inline ? 0 : 4, 0, $flags));
    }

    public static function getNumericKeyData()
    {
        yield 'Sparse integer keys' => [
            [0 => 'foo', 2 => 'bar'],
            false,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "'0': foo\n'2': bar\n",
        ];

        yield 'Negative integer key' => [
            [-1 => 'foo'],
            true,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '-1': foo }",
        ];

        yield 'Mixed keys' => [
            ['name' => 'foo', 0 => 'bar'],
            true,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ name: foo, '0': bar }",
        ];

        yield 'Int key with flag inline' => [
            [200 => 'foo'],
            true,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '200': foo }",
        ];

        yield 'Int key without flag inline' => [
            [200 => 'foo'],
            true,
            0,
            '{ 200: foo }',
        ];

        $expected = <<<'YAML'
            '200': foo

            YAML;

        yield 'Int key with flag' => [
            [200 => 'foo'],
            false,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            $expected,
        ];

        $expected = <<<'YAML'
            200: foo

            YAML;

        yield 'Int key without flag' => [
            [200 => 'foo'],
            false,
            0,
            $expected,
        ];

        $expected = <<<'YAML'
            - 200
            - foo

            YAML;

        yield 'List array with flag' => [
            [200, 'foo'],
            false,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            $expected,
        ];

        $expected = <<<'YAML'
            '200': !number 5

            YAML;

        yield 'Int tagged value with flag' => [
            [
                200 => new TaggedValue('number', 5),
            ],
            false,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            $expected,
        ];

        $expected = <<<'YAML'
            200: !number 5

            YAML;

        yield 'Int tagged value without flag' => [
            [
                200 => new TaggedValue('number', 5),
            ],
            false,
            0,
            $expected,
        ];
    }

    public function testDumpIdeographicSpaces()
    {
        $expected = <<<YAML
            alone: '　'
            within_string: 'a　b'
            regular_space: 'a b'

            YAML;
        $this->assertSame($expected, $this->dumper->dump([
            'alone' => '　',
            'within_string' => 'a　b',
            'regular_space' => 'a b',
        ], 2));
    }

    #[DataProvider('getDateTimeData')]
    public function testDumpDateTime(array $input, string $expected)
    {
        $this->assertSame($expected, rtrim($this->dumper->dump($input, 1)));
    }

    public static function getDateTimeData()
    {
        yield 'Date without subsecond precision' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03Z')],
            'date: 2023-01-24T01:02:03+00:00',
        ];

        yield 'Date with one digit for milliseconds' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03.4Z')],
            'date: 2023-01-24T01:02:03.400+00:00',
        ];

        yield 'Date with two digits for milliseconds' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03.45Z')],
            'date: 2023-01-24T01:02:03.450+00:00',
        ];

        yield 'Date with full milliseconds' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03.456Z')],
            'date: 2023-01-24T01:02:03.456+00:00',
        ];

        yield 'Date with four digits for microseconds' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03.4567Z')],
            'date: 2023-01-24T01:02:03.456700+00:00',
        ];

        yield 'Date with five digits for microseconds' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03.45678Z')],
            'date: 2023-01-24T01:02:03.456780+00:00',
        ];

        yield 'Date with full microseconds' => [
            ['date' => new \DateTimeImmutable('2023-01-24T01:02:03.456789Z')],
            'date: 2023-01-24T01:02:03.456789+00:00',
        ];
    }

    public static function getDumpCompactNestedMapping()
    {
        $data = [
            'planets' => [
                [
                    'name' => 'Mercury',
                    'distance' => 57910000,
                    'properties' => [
                        ['name' => 'size', 'value' => 4879],
                        ['name' => 'moons', 'value' => 0],
                        [[[]]],
                    ],
                ],
                [
                    'name' => 'Jupiter',
                    'distance' => 778500000,
                    'properties' => [
                        ['name' => 'size', 'value' => 139820],
                        ['name' => 'moons', 'value' => 79],
                        [[]],
                    ],
                ],
            ],
        ];

        yield 'Compact nested mapping 1' => [
            $data,
            <<<YAML
                planets:
                 - name: Mercury
                   distance: 57910000
                   properties:
                    - name: size
                      value: 4879
                    - name: moons
                      value: 0
                    -
                     -
                      - {}
                 - name: Jupiter
                   distance: 778500000
                   properties:
                    - name: size
                      value: 139820
                    - name: moons
                      value: 79
                    -
                     - {}

                YAML,
            1,
        ];

        yield 'Compact nested mapping 2' => [
            $data,
            <<<YAML
                planets:
                  - name: Mercury
                    distance: 57910000
                    properties:
                      - name: size
                        value: 4879
                      - name: moons
                        value: 0
                      -
                        -
                          - {}
                  - name: Jupiter
                    distance: 778500000
                    properties:
                      - name: size
                        value: 139820
                      - name: moons
                        value: 79
                      -
                        - {}

                YAML,
            2,
        ];

        yield 'Compact nested mapping 3' => [
            $data,
            <<<YAML
                planets:
                   - name: Mercury
                     distance: 57910000
                     properties:
                        - name: size
                          value: 4879
                        - name: moons
                          value: 0
                        -
                           -
                              - {}
                   - name: Jupiter
                     distance: 778500000
                     properties:
                        - name: size
                          value: 139820
                        - name: moons
                          value: 79
                        -
                           - {}

                YAML,
            3,
        ];

        yield 'Compact nested mapping 4' => [
            $data,
            <<<YAML
                planets:
                    - name: Mercury
                      distance: 57910000
                      properties:
                          - name: size
                            value: 4879
                          - name: moons
                            value: 0
                          -
                              -
                                  - {}
                    - name: Jupiter
                      distance: 778500000
                      properties:
                          - name: size
                            value: 139820
                          - name: moons
                            value: 79
                          -
                              - {}

                YAML,
            4,
        ];

        yield 'Compact nested mapping 2 and inline 4' => [
            $data,
            <<<YAML
                planets:
                  - name: Mercury
                    distance: 57910000
                    properties:
                      - { name: size, value: 4879 }
                      - { name: moons, value: 0 }
                      - [[{}]]
                  - name: Jupiter
                    distance: 778500000
                    properties:
                      - { name: size, value: 139820 }
                      - { name: moons, value: 79 }
                      - [{}]

                YAML,
            2,
            4,
        ];
    }

    #[DataProvider('getDumpCompactNestedMapping')]
    public function testDumpCompactNestedMapping(array $data, string $expected, int $indentation, int $inline = 10)
    {
        $dumper = new Dumper($indentation);
        $actual = $dumper->dump($data, $inline, 0, Yaml::DUMP_COMPACT_NESTED_MAPPING);
        $this->assertSame($expected, $actual);
        $this->assertSameData($data, $this->parser->parse($actual));
    }

    public function testDumpedMergeKeyStringCanBeParsedBack()
    {
        $data = ['<<' => 'foo', 'nested' => ['<<' => ['a' => 1]], 'list' => [['<<' => 'bar']]];

        $this->assertSame($data, Yaml::parse($this->dumper->dump($data, 0)));
        $this->assertSame($data, Yaml::parse($this->dumper->dump($data, 10)));
    }

    private function assertSameData($expected, $actual)
    {
        $this->assertEquals($expected, $actual);
        $this->assertSame(
            var_export($expected, true),
            var_export($actual, true)
        );
    }
}

class A
{
    public $a = 'foo';
}
