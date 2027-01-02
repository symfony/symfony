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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

class ParserTest extends TestCase
{
    private ?Parser $parser;

    protected function setUp(): void
    {
        $this->parser = new Parser();
    }

    protected function tearDown(): void
    {
        $this->parser = null;
    }

    public function testTopLevelNumber()
    {
        $yml = '5';
        $data = $this->parser->parse($yml);
        $expected = 5;
        $this->assertSameData($expected, $data);
    }

    public function testTopLevelNull()
    {
        $yml = 'null';
        $data = $this->parser->parse($yml);
        $expected = null;
        $this->assertSameData($expected, $data);
    }

    public function testEmptyValueInExpandedMappingIsSupported()
    {
        $yml = <<<'YAML'
            foo:
                bar:
                baz: qux
            YAML;

        $data = $this->parser->parse($yml);
        $expected = ['foo' => ['bar' => null, 'baz' => 'qux']];
        $this->assertSameData($expected, $data);
    }

    public function testEmptyValueInExpandedSequenceIsSupported()
    {
        $yml = <<<'YAML'
            foo:
                - bar
                -
                - baz
            YAML;

        $data = $this->parser->parse($yml);
        $expected = ['foo' => ['bar', null, 'baz']];
        $this->assertSameData($expected, $data);
    }

    public function testTaggedValueTopLevelNumber()
    {
        $yml = '!number 5';
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);
        $expected = new TaggedValue('number', 5);
        $this->assertSameData($expected, $data);
    }

    public function testTaggedValueTopLevelNull()
    {
        $yml = '!tag null';
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSameData(new TaggedValue('tag', null), $data);
    }

    public function testTaggedValueTopLevelString()
    {
        $yml = '!user barbara';
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);
        $expected = new TaggedValue('user', 'barbara');
        $this->assertSameData($expected, $data);
    }

    public function testTaggedValueTopLevelAssocInline()
    {
        $yml = '!user { name: barbara }';
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);
        $expected = new TaggedValue('user', ['name' => 'barbara']);
        $this->assertSameData($expected, $data);
    }

    public function testTaggedValueTopLevelAssoc()
    {
        $yml = <<<'YAML'
            !user
            name: barbara
            YAML;
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);
        $expected = new TaggedValue('user', ['name' => 'barbara']);
        $this->assertSameData($expected, $data);
    }

    public function testTaggedValueTopLevelList()
    {
        $yml = <<<'YAML'
            !users
            - barbara
            YAML;
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);
        $expected = new TaggedValue('users', ['barbara']);
        $this->assertSameData($expected, $data);
    }

    #[DataProvider('provideTaggedValueTopLevelOnNextLine')]
    public function testTaggedValueTopLevelOnNextLine(string $yml, mixed $value)
    {
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSameData(new TaggedValue('tag', $value), $data);
    }

    public static function provideTaggedValueTopLevelOnNextLine(): iterable
    {
        yield 'empty mapping' => ["!tag\n{  }", []];
        yield 'empty sequence' => ["!tag\n[]", []];
        yield 'inline mapping' => ["!tag\n{ a: 1 }", ['a' => 1]];
        yield 'inline sequence' => ["!tag\n[1, 2]", [1, 2]];
        yield 'double-quoted string' => ["!tag\n\"a\"", 'a'];
        yield 'single-quoted string' => ["!tag\n'a'", 'a'];
    }

    public function testTaggedValueNestedOnNextLine()
    {
        $data = $this->parser->parse("a:\n  !tag\n  [1]", Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSameData(['a' => new TaggedValue('tag', [1])], $data);
    }

    public function testTaggedValueWithoutValue()
    {
        $this->assertSameData(['foo' => new TaggedValue('custom', ''), 'bar' => 1], $this->parser->parse("foo: !custom\nbar: 1", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData(['foo' => new TaggedValue('custom', '')], $this->parser->parse('foo: !custom # comment', Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData([['a' => new TaggedValue('custom', '')], 'b'], $this->parser->parse("- a: !custom\n- b", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData(['foo' => new TaggedValue('custom', ['a', 'b'])], $this->parser->parse("foo: !custom\n- a\n- b", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData(new TaggedValue('custom', ''), $this->parser->parse("!custom\n", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData(new TaggedValue('custom', ''), $this->parser->parse("!custom # comment\n", Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testAnchorAfterTag()
    {
        $this->assertSameData(['foo' => new TaggedValue('custom', 'x'), 'bar' => new TaggedValue('custom', 'x')], $this->parser->parse("foo: !custom &a x\nbar: *a", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData([new TaggedValue('custom', ['b' => 1]), new TaggedValue('custom', ['b' => 1])], $this->parser->parse("- !custom &a\n  b: 1\n- *a", Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testEmptyMappingKeyWithTag()
    {
        $this->assertSame(['' => 'v'], $this->parser->parse('!!str : v'));
        $this->assertSame(['a' => 1, '' => 'v'], $this->parser->parse("a: 1\n!!str : v"));
    }

    public function testEmptyMappingKeyWithCustomTag()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The string "!custom" could not be parsed');

        $this->parser->parse('!custom : v', Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testTaggedTextAsListItem()
    {
        $yml = <<<'YAML'
            - !text |
              first line
            YAML;
        $data = $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS);
        $this->assertSameData([new TaggedValue('text', 'first line')], $data);
    }

    public function testTaggedBlockScalarsAsListItems()
    {
        $yml = <<<'YAML'
            - !text |
              first line
              second line
            - !text >-
              folded
              text
            - !!binary |
              SGVsbG8=
            - plain
            YAML;
        $expected = [new TaggedValue('text', "first line\nsecond line\n"), new TaggedValue('text', 'folded text'), 'Hello', 'plain'];
        $this->assertSameData($expected, $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testCoreTagsOnBlockScalars()
    {
        $this->assertSame(['key' => "a\nb\n", 'last' => 'c'], $this->parser->parse("key: !!str |\n  a\n  b\nlast: c"));
        $this->assertSame(['key' => "a b\n", 'last' => 'c'], $this->parser->parse("key: !!str >\n  a\n  b\nlast: c"));
        $this->assertSame(["a\nb", 'c'], $this->parser->parse("- !!str |-\n  a\n  b\n- c"));
        $this->assertSame(['key' => 1.5, 'last' => 'c'], $this->parser->parse("key: !!float |\n  1.5\nlast: c"));
        $this->assertSame(['key' => 'Hello', 'last' => 'c'], $this->parser->parse("key: !!binary |\n  SGVsbG8=\nlast: c"));
    }

    public function testTaggedBlockScalarInNestedList()
    {
        $yml = <<<'YAML'
            foo:
              - !text |
                a
                b
            YAML;
        $this->assertSameData(['foo' => [new TaggedValue('text', "a\nb")]], $this->parser->parse($yml, Yaml::PARSE_CUSTOM_TAGS));
    }

    #[DataProvider('getBlockScalarsAsRootNode')]
    public function testBlockScalarAsRootNode(string $yaml, mixed $expected)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function getBlockScalarsAsRootNode(): iterable
    {
        yield 'literal' => ["|\n  first line\n  second line\n", "first line\nsecond line\n"];
        yield 'folded' => [">\n  folded\n  text\n", "folded text\n"];
        yield 'tagged' => ["!text |\n  first line\n  second line\n", new TaggedValue('text', "first line\nsecond line\n")];
        yield 'tagged with strip chomping' => ["!text |-\n  first line\n  second line\n", new TaggedValue('text', "first line\nsecond line")];
        yield 'tagged with keep chomping' => ["!text |+\n  first line\n\n", new TaggedValue('text', "first line\n\n")];
        yield 'tagged with indentation indicator' => ["!text |2\n    indented\n  line\n", new TaggedValue('text', "  indented\nline\n")];
        yield 'binary' => ["!!binary |\n  SGVsbG8=\n", 'Hello'];
        yield 'surrounded by comments' => ["# comment\n!text | # comment\n  first line\n# comment\n", new TaggedValue('text', "first line\n")];
        yield 'indented comment-like content' => ["|\n  # not a comment\n", "# not a comment\n"];
        yield 'empty literal' => ["|\n", ''];
        yield 'empty literal at the end of the document' => ['|', ''];
        yield 'empty literal followed by blank lines' => ["|\n\n  \n", ''];
        yield 'empty literal with strip chomping' => ["|-\n\n", ''];
        yield 'empty literal with keep chomping' => ["|+\n\n  \n", "\n\n"];
        yield 'empty folded' => [">\n\n", ''];
        yield 'empty folded with strip chomping' => [">-\n", ''];
        yield 'empty folded with keep chomping' => [">+\n\n", "\n"];
        yield 'empty tagged' => ["!text |\n", new TaggedValue('text', '')];
        yield 'empty tagged with keep chomping' => ["!text >+\n\n", new TaggedValue('text', "\n")];
        yield 'empty followed by comments' => ["# comment\n|+ # comment\n\n# comment\n\n", "\n"];
        yield 'whitespace-only content with indentation indicator' => ["|1\n  \n", " \n"];
        yield 'tab between the tag and the header' => ["!text\t>\n  folded\n  text\n", new TaggedValue('text', "folded text\n")];
        yield 'on the document start marker line' => ["--- |\n  first line\n  second line\n", "first line\nsecond line\n"];
        yield 'tagged on the document start marker line' => ["--- !text >-\n  folded\n  text\n", new TaggedValue('text', 'folded text')];
        yield 'with an anchor on the document start marker line' => ["--- &anchor |\n  first line\n", "first line\n"];
        yield 'tab after the document start marker' => ["---\t>\n  folded\n  text\n", "folded text\n"];
        yield 'anchor before tag on the document start marker line' => ["--- &anchor !text |\n  first line\n", new TaggedValue('text', "first line\n")];
        yield 'tag before anchor on the document start marker line' => ["--- !text &anchor |\n  first line\n", new TaggedValue('text', "first line\n")];
        yield 'CRLF line endings' => ["--- >\r\n  folded\r\n  text\r\n", "folded text\n"];
    }

    public function testBlockScalarAsRootNodeFollowedByContent()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unable to parse at line 3 (near "foo: bar").');

        $this->parser->parse("!text |\n  first line\nfoo: bar\n", Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testEmptyBlockScalarAsRootNodeFollowedByContent()
    {
        $this->expectException(ParseException::class);

        $this->parser->parse("|\n# comment\nfoo: bar\n");
    }

    public function testInvalidBinaryBlockScalarAsRootNode()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('length must be a multiple of four (2 bytes given) at line 2');

        $this->parser->parse("# comment\n!!binary |\n  QQ\n");
    }

    #[DataProvider('getCustomTaggedBlockScalars')]
    public function testCustomTagOnBlockScalarRequiresCustomTagsFlag(string $yaml, mixed $expected, int $line, string $header)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('Tags support is not enabled. Enable the "Yaml::PARSE_CUSTOM_TAGS" flag to use "!foo" at line %d (near "%s").', $line, $header));

        $this->parser->parse($yaml);
    }

    public static function getCustomTaggedBlockScalars(): iterable
    {
        yield 'mapping value' => ["first: a\nkey: !foo |\n  b\nlast: c", ['first' => 'a', 'key' => new TaggedValue('foo', "b\n"), 'last' => 'c'], 2, 'key: !foo |'];
        yield 'folded mapping value' => ["key: !foo >-\n  b\n  c", ['key' => new TaggedValue('foo', 'b c')], 1, 'key: !foo >-'];
        yield 'sequence item' => ["- a\n- !foo |\n  b\n- c", ['a', new TaggedValue('foo', "b\n"), 'c'], 2, '- !foo |'];
        yield 'root node' => ["!foo |\n  b\n", new TaggedValue('foo', "b\n"), 1, '!foo |'];
        yield 'empty root node' => ["# comment\n!foo |\n", new TaggedValue('foo', ''), 2, '!foo |'];
    }

    public function testCoreTagsOnBlockScalarsResolveLikeOnInlineScalars()
    {
        $this->assertSame(['key' => 42, 'last' => 'c'], $this->parser->parse("key: !!int |-\n  42\nlast: c"));
        $this->assertSame(['key' => true, 'last' => 'c'], $this->parser->parse("key: !!bool |-\n  true\nlast: c"));
        $this->assertSame(['key' => null, 'last' => 'c'], $this->parser->parse("key: !!null |-\n  ~\nlast: c"));
        $this->assertSame(['key' => 1.5, 'last' => 'c'], $this->parser->parse("key: !!float |\n  1.5\nlast: c"));
        $this->assertSame(42, $this->parser->parse("!!int |-\n  42\n"));
    }

    public function testInvalidCoreTagValueOnBlockScalar()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The value "abc" is not a valid "!!float" value');

        $this->parser->parse("key: !!float |-\n  abc\n");
    }

    public function testUnsupportedBuiltInTagOnBlockScalar()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The built-in tag "!!set" is not implemented at line 1');

        $this->parser->parse("key: !!set |\n  a\n", Yaml::PARSE_CUSTOM_TAGS);
    }

    #[DataProvider('getDataFormSpecifications')]
    public function testSpecifications($expected, $yaml, $comment)
    {
        $this->assertEquals($expected, var_export($this->parser->parse($yaml), true), $comment);
    }

    public static function getDataFormSpecifications()
    {
        return self::loadTestsFromFixtureFiles('index.yml');
    }

    public static function getNonStringMappingKeysData()
    {
        return self::loadTestsFromFixtureFiles('nonStringKeys.yml');
    }

    #[DataProvider('invalidIndentation')]
    public function testTabsAsIndentationInYaml(string $given, string $expectedMessage)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($expectedMessage);
        $this->parser->parse($given);
    }

    public static function invalidIndentation(): array
    {
        return [
            [
                "foo:\n\tbar",
                "A YAML file cannot contain tabs as indentation at line 2 (near \"\tbar\").",
            ],
            [
                "foo:\n \tbar",
                "A YAML file cannot contain tabs as indentation at line 2 (near \"\tbar\").",
            ],
            [
                "foo:\n\t bar",
                "A YAML file cannot contain tabs as indentation at line 2 (near \"\t bar\").",
            ],
            [
                "foo:\n \t bar",
                "A YAML file cannot contain tabs as indentation at line 2 (near \"\t bar\").",
            ],
        ];
    }

    public function testNonBreakingSpaceIsNotAWhitespaceSeparator()
    {
        $this->assertSame("-\u{A0}foo", $this->parser->parse("-\u{A0}foo"));
    }

    public function testParseStripsByteOrderMarkAtStartOfStream()
    {
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("\u{FEFF}foo: bar"));
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("\u{FEFF}---\nfoo: bar"));
        $this->assertSame([1, 2], $this->parser->parse("\u{FEFF}[1, 2]"));
        $this->assertSame('foo', $this->parser->parse("\u{FEFF}foo"));
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("\u{FEFF}# a comment\nfoo: bar"));
        $this->assertNull($this->parser->parse("\u{FEFF}"));
    }

    public function testParseKeepsByteOrderMarkInsideTheDocument()
    {
        $this->assertSame(['foo' => ["\u{FEFF}bar" => 'baz']], $this->parser->parse("foo:\n  \u{FEFF}bar: baz"));
        $this->assertSame([["\u{FEFF}bar" => 'baz']], $this->parser->parse("- \u{FEFF}bar: baz"));
        $this->assertSame(['foo' => 1, "\u{FEFF}bar" => 2], $this->parser->parse("foo: 1\n\u{FEFF}bar: 2"));
    }

    public function testParserIsStateless()
    {
        $yamlString = '# translations/messages.en.yaml

';
        $this->parser->parse($yamlString);
        $this->parser->parse($yamlString);

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage("A YAML file cannot contain tabs as indentation at line 2 (near \"\tabc\")");

        $this->parser->parse("abc:\n\tabc");
    }

    #[DataProvider('validTokenSeparators')]
    public function testValidTokenSeparation(string $given, array $expected)
    {
        $actual = $this->parser->parse($given);
        $this->assertSameData($expected, $actual);
    }

    public static function validTokenSeparators(): array
    {
        return [
            [
                'foo: bar',
                ['foo' => 'bar'],
            ],
            [
                "foo:\tbar",
                ['foo' => 'bar'],
            ],
            [
                "foo: \tbar",
                ['foo' => 'bar'],
            ],
            [
                "foo:\t bar",
                ['foo' => 'bar'],
            ],
        ];
    }

    public function testEndOfTheDocumentMarker()
    {
        $yaml = <<<'EOF'
            --- %YAML:1.0
            foo
            ...
            EOF;

        $this->assertEquals('foo', $this->parser->parse($yaml));
    }

    public static function getBlockChompingTests()
    {
        $tests = [];

        $yaml = <<<'EOF'
            foo: |-
                one
                two
            bar: |-
                one
                two

            EOF;
        $expected = [
            'foo' => "one\ntwo",
            'bar' => "one\ntwo",
        ];
        $tests['Literal block chomping strip with single trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |-
                one
                two

            bar: |-
                one
                two


            EOF;
        $expected = [
            'foo' => "one\ntwo",
            'bar' => "one\ntwo",
        ];
        $tests['Literal block chomping strip with multiple trailing newlines'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            {}


            EOF;
        $expected = [];
        $tests['Literal block chomping strip with multiple trailing newlines after a 1-liner'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |-
                one
                two
            bar: |-
                one
                two
            EOF;
        $expected = [
            'foo' => "one\ntwo",
            'bar' => "one\ntwo",
        ];
        $tests['Literal block chomping strip without trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |
                one
                two
            bar: |
                one
                two

            EOF;
        $expected = [
            'foo' => "one\ntwo\n",
            'bar' => "one\ntwo\n",
        ];
        $tests['Literal block chomping clip with single trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |
                one
                two

            bar: |
                one
                two


            EOF;
        $expected = [
            'foo' => "one\ntwo\n",
            'bar' => "one\ntwo\n",
        ];
        $tests['Literal block chomping clip with multiple trailing newlines'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo:
            - bar: |
                one

                two
            EOF;
        $expected = [
            'foo' => [
                [
                    'bar' => "one\n\ntwo",
                ],
            ],
        ];
        $tests['Literal block chomping clip with embedded blank line inside unindented collection'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |
                one
                two
            bar: |
                one
                two
            EOF;
        $expected = [
            'foo' => "one\ntwo\n",
            'bar' => "one\ntwo",
        ];
        $tests['Literal block chomping clip without trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |+
                one
                two
            bar: |+
                one
                two

            EOF;
        $expected = [
            'foo' => "one\ntwo\n",
            'bar' => "one\ntwo\n",
        ];
        $tests['Literal block chomping keep with single trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |+
                one
                two

            bar: |+
                one
                two


            EOF;
        $expected = [
            'foo' => "one\ntwo\n\n",
            'bar' => "one\ntwo\n\n",
        ];
        $tests['Literal block chomping keep with multiple trailing newlines'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: |+
                one
                two
            bar: |+
                one
                two
            EOF;
        $expected = [
            'foo' => "one\ntwo\n",
            'bar' => "one\ntwo",
        ];
        $tests['Literal block chomping keep without trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >-
                one
                two
            bar: >-
                one
                two

            EOF;
        $expected = [
            'foo' => 'one two',
            'bar' => 'one two',
        ];
        $tests['Folded block chomping strip with single trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >-
                one
                two

            bar: >-
                one
                two


            EOF;
        $expected = [
            'foo' => 'one two',
            'bar' => 'one two',
        ];
        $tests['Folded block chomping strip with multiple trailing newlines'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >-
                one
                two
            bar: >-
                one
                two
            EOF;
        $expected = [
            'foo' => 'one two',
            'bar' => 'one two',
        ];
        $tests['Folded block chomping strip without trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >
                one
                two
            bar: >
                one
                two

            EOF;
        $expected = [
            'foo' => "one two\n",
            'bar' => "one two\n",
        ];
        $tests['Folded block chomping clip with single trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >
                one
                two

            bar: >
                one
                two


            EOF;
        $expected = [
            'foo' => "one two\n",
            'bar' => "one two\n",
        ];
        $tests['Folded block chomping clip with multiple trailing newlines'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >
                one
                two
            bar: >
                one
                two
            EOF;
        $expected = [
            'foo' => "one two\n",
            'bar' => 'one two',
        ];
        $tests['Folded block chomping clip without trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >+
                one
                two
            bar: >+
                one
                two

            EOF;
        $expected = [
            'foo' => "one two\n",
            'bar' => "one two\n",
        ];
        $tests['Folded block chomping keep with single trailing newline'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >+
                one
                two

            bar: >+
                one
                two


            EOF;
        $expected = [
            'foo' => "one two\n\n",
            'bar' => "one two\n\n",
        ];
        $tests['Folded block chomping keep with multiple trailing newlines'] = [$expected, $yaml];

        $yaml = <<<'EOF'
            foo: >+
                one
                two
            bar: >+
                one
                two
            EOF;
        $expected = [
            'foo' => "one two\n",
            'bar' => 'one two',
        ];
        $tests['Folded block chomping keep without trailing newline'] = [$expected, $yaml];

        return $tests;
    }

    #[DataProvider('getBlockChompingTests')]
    public function testBlockChomping($expected, $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testBlockLiteralWithLeadingNewlines()
    {
        $yaml = <<<'EOF'
            foo: |-


                bar

            EOF;
        $expected = [
            'foo' => "\n\nbar",
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testSinglePairMappingsWithQuotedKeysInMultiLineFlowSequences()
    {
        $expected = ['implicit block key' => [['implicit flow key' => 'value']]];

        $this->assertSame($expected, $this->parser->parse("'implicit block key' : [\n  'implicit flow key' : value,\n ]"));
        $this->assertSame($expected, $this->parser->parse("\"implicit block key\" : [\n  \"implicit flow key\" : value,\n ]"));
        $this->assertSame(['a' => [['b' => 1], ['c' => 2], 'd']], $this->parser->parse("a: [ 'b' : 1,\n  \"c\":2,\n  d ]"));
    }

    public function testBlockScalarsWithoutContent()
    {
        $this->assertSame(['strip' => '', 'clip' => '', 'keep' => "\n"], $this->parser->parse("strip: >-\n\nclip: >\n\nkeep: |+\n\n"));
        $this->assertSame(['a' => '', 'b' => 'c'], $this->parser->parse("a: |\nb: c"));
        $this->assertSame(['a' => '', 'b' => 'c'], $this->parser->parse("a: |\n\n\nb: c"));
        $this->assertSame(['a' => "\n\n", 'b' => 'c'], $this->parser->parse("a: |+\n\n\nb: c"));
        $this->assertSame(['a' => ''], $this->parser->parse("a: |\n\n\n"));
        $this->assertSame(['a' => "\n\n"], $this->parser->parse("a: >+\n\n\n"));
        $this->assertSame(['a' => '', 'b' => 'c'], $this->parser->parse("a: |\n# comment\nb: c"));
        $this->assertSame(['a' => "\n", 'b' => 'c'], $this->parser->parse("a: |+\n\n# comment\n\nb: c"));
        $this->assertSame(['', 'b'], $this->parser->parse("- >\n\n- b"));
        $this->assertSame(['a' => ['b' => "\n\n"], 'c' => 'd'], $this->parser->parse("a:\n  b: |+\n  \n\nc: d"));
    }

    public function testSpacesOnlyLinesInBlockScalarsWithIndentationIndicator()
    {
        $this->assertSame(['a' => "  \nt\n"], $this->parser->parse("a: |2\n    \n  t\n"));
        $this->assertSame(['a' => "  \n"], $this->parser->parse("a: |1\n   \n"));
    }

    public function testLineBreaksAroundMoreIndentedLinesInFoldedBlocks()
    {
        $this->assertSame(['a' => " t\nu\n"], $this->parser->parse("a: >2\n   t\n  u\n"));
        $this->assertSame(['a' => "\n t\n"], $this->parser->parse("a: >1\n\n  t\n"));
        $this->assertSame(['a' => "a\n b\n\nc\n"], $this->parser->parse("a: >\n  a\n   b\n\n  c\n"));
    }

    public function testTabLedLinesAreMoreIndentedInFoldedBlocks()
    {
        $this->assertSame(['k' => "\t\nregular\n"], $this->parser->parse("k: >\n  \t\n  regular\n"));
        $this->assertSame(['k' => "first \n\n\t second\n\nthird\n"], $this->parser->parse("k: >\n  first \n  \n  \t second\n\n  third\n"));
    }

    public function testTabsInBlockScalarHeaders()
    {
        $this->assertSame(['k' => "first\n"], $this->parser->parse("k: >\t# header\n  first\n"));
        $this->assertSameData(['k' => new TaggedValue('text', "first second\n")], $this->parser->parse("k: !text\t>\n  first\n  second\n", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData([new TaggedValue('text', "first\n"), 'b'], $this->parser->parse("- !text\t|\n  first\n- b\n", Yaml::PARSE_CUSTOM_TAGS));
        $this->assertSameData([['a' => new TaggedValue('text', "\n")], 'b'], $this->parser->parse("- a: !text\t|+\n\n- b\n", Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testHashLedLinesAfterMoreIndentedEmptyLinesAreBlockScalarContent()
    {
        $this->assertSame(['k' => "\n# comment\ntext", 'next' => 1], $this->parser->parse("k: |-\n     \n    # comment\n    text\nnext: 1\n"));
        $this->assertSame(['k' => "\n# comment\n", 'next' => 1], $this->parser->parse("k: |+\n   \n  # comment\nnext: 1\n"));
        $this->assertSame(['k' => "\n# comment\n"], $this->parser->parse("k: >\n   \n  # comment\n"));
        $this->assertSame(["\n\n# detected\n"], $this->parser->parse("- >\n \n  \n  # detected\n"));
    }

    public function testObjectSupportEnabled()
    {
        $input = <<<'EOF'
            foo: !php/object O:30:"Symfony\Component\Yaml\Tests\B":1:{s:1:"b";s:3:"foo";}
            bar: 1
            EOF;
        $this->assertSameData(['foo' => new B(), 'bar' => 1], $this->parser->parse($input, Yaml::PARSE_OBJECT), '->parse() is able to parse objects');
    }

    public function testObjectSupportDisabledButNoExceptions()
    {
        $input = <<<'EOF'
            foo: !php/object O:30:"Symfony\Tests\Component\Yaml\B":1:{s:1:"b";s:3:"foo";}
            bar: 1
            EOF;
        $this->assertSameData(['foo' => null, 'bar' => 1], $this->parser->parse($input), '->parse() does not parse objects');
    }

    #[DataProvider('getObjectForMapTests')]
    public function testObjectForMap($yaml, $expected)
    {
        $flags = Yaml::PARSE_OBJECT_FOR_MAP;

        $this->assertSameData($expected, $this->parser->parse($yaml, $flags));
    }

    public static function getObjectForMapTests()
    {
        $tests = [];

        $yaml = <<<'EOF'
            foo:
                fiz: [cat]
            EOF;
        $expected = new \stdClass();
        $expected->foo = new \stdClass();
        $expected->foo->fiz = ['cat'];
        $tests['mapping'] = [$yaml, $expected];

        $yaml = '{ "foo": "bar", "fiz": "cat" }';
        $expected = new \stdClass();
        $expected->foo = 'bar';
        $expected->fiz = 'cat';
        $tests['inline-mapping'] = [$yaml, $expected];

        $yaml = "foo: bar\nbaz: foobar";
        $expected = new \stdClass();
        $expected->foo = 'bar';
        $expected->baz = 'foobar';
        $tests['object-for-map-is-applied-after-parsing'] = [$yaml, $expected];

        $yaml = <<<'EOT'
            array:
              - key: one
              - key: two
            EOT;
        $expected = new \stdClass();
        $expected->array = [];
        $expected->array[0] = new \stdClass();
        $expected->array[0]->key = 'one';
        $expected->array[1] = new \stdClass();
        $expected->array[1]->key = 'two';
        $tests['nest-map-and-sequence'] = [$yaml, $expected];

        $yaml = <<<'YAML'
            map:
              1: one
              2: two
            YAML;
        $expected = new \stdClass();
        $expected->map = new \stdClass();
        $expected->map->{1} = 'one';
        $expected->map->{2} = 'two';
        $tests['numeric-keys'] = [$yaml, $expected];

        $yaml = <<<'YAML'
            map:
              '0': one
              '1': two
            YAML;
        $expected = new \stdClass();
        $expected->map = new \stdClass();
        $expected->map->{0} = 'one';
        $expected->map->{1} = 'two';
        $tests['zero-indexed-numeric-keys'] = [$yaml, $expected];

        return $tests;
    }

    public function testObjectsSupportDisabledWithExceptions()
    {
        $yaml = <<<'EOF'
            foo: !php/object:O:30:"Symfony\Tests\Component\Yaml\B":1:{s:1:"b";s:3:"foo";}
            bar: 1
            EOF;

        $this->expectException(ParseException::class);

        $this->parser->parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    }

    public function testMappingKeyInMultiLineStringThrowsException()
    {
        $yaml = <<<'EOF'
            data:
                dbal:wrong
                    default_connection: monolith
            EOF;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Mapping values are not allowed in multi-line blocks at line 2 (near "dbal:wrong").');

        $this->parser->parse($yaml);
    }

    public function testCanParseContentWithTrailingSpaces()
    {
        $yaml = "items:  \n  foo: bar";

        $expected = [
            'items' => ['foo' => 'bar'],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    #[RequiresPhpExtension('iconv')]
    public function testNonUtf8Exception()
    {
        $yamls = [
            iconv('UTF-8', 'ISO-8859-1', "foo: 'äöüß'"),
            iconv('UTF-8', 'ISO-8859-15', "euro: '€'"),
            iconv('UTF-8', 'CP1252', "cp1252: '©ÉÇáñ'"),
        ];

        foreach ($yamls as $yaml) {
            try {
                $this->parser->parse($yaml);

                $this->fail('charsets other than UTF-8 are rejected.');
            } catch (\Exception $e) {
                $this->assertInstanceOf(ParseException::class, $e, 'charsets other than UTF-8 are rejected.');
            }
        }
    }

    public function testUnindentedCollectionException()
    {
        $yaml = <<<'EOF'

            collection:
            -item1
            -item2
            -item3

            EOF;

        $this->expectException(ParseException::class);

        $this->parser->parse($yaml);
    }

    public function testShortcutKeyUnindentedCollectionException()
    {
        $yaml = <<<'EOF'

            collection:
            -  key: foo
              foo: bar

            EOF;

        $this->expectException(ParseException::class);

        $this->parser->parse($yaml);
    }

    public function testMultipleDocumentsNotSupportedException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('/^Multiple documents are not supported.+/');
        Yaml::parse(<<<'EOL'
            # Ranking of 1998 home runs
            ---
            - Mark McGwire
            - Sammy Sosa
            - Ken Griffey

            # Team ranking
            ---
            - Chicago Cubs
            - St Louis Cardinals
            EOL
        );
    }

    public function testSequenceInAMapping()
    {
        $this->expectException(ParseException::class);
        Yaml::parse(<<<'EOF'
            yaml:
              hash: me
              - array stuff
            EOF
        );
    }

    public function testSequenceInMappingStartedBySingleDashLine()
    {
        $yaml = <<<'EOT'
            a:
            -
              b:
              -
                bar: baz
            - foo
            d: e
            EOT;
        $expected = [
            'a' => [
                [
                    'b' => [
                        [
                            'bar' => 'baz',
                        ],
                    ],
                ],
                'foo',
            ],
            'd' => 'e',
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testSequenceFollowedByCommentEmbeddedInMapping()
    {
        $yaml = <<<'EOT'
            a:
                b:
                    - c
            # comment
                d: e
            EOT;
        $expected = [
            'a' => [
                'b' => ['c'],
                'd' => 'e',
            ],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testNonStringFollowedByCommentEmbeddedInMapping()
    {
        $yaml = <<<'EOT'
            a:
                b:
                    {}
            # comment
                d:
                    1.1
            # another comment
            EOT;
        $expected = [
            'a' => [
                'b' => [],
                'd' => 1.1,
            ],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function getParseExceptionNotAffectedMultiLineStringLastResortParsing()
    {
        $tests = [];

        $yaml = <<<'EOT'
            a
                b:
            EOT;
        $tests['parse error on first line'] = [$yaml];

        $yaml = <<<'EOT'
            a

            b
                c:
            EOT;
        $tests['parse error due to inconsistent indentation'] = [$yaml];

        $yaml = <<<'EOT'
             &  *  !  |  >  '  "  %  @  ` #, { asd a;sdasd }-@^qw3
            EOT;
        $tests['symfony/symfony/issues/22967#issuecomment-322067742'] = [$yaml];

        return $tests;
    }

    #[DataProvider('getParseExceptionNotAffectedMultiLineStringLastResortParsing')]
    public function testParseExceptionNotAffectedByMultiLineStringLastResortParsing($yaml)
    {
        $this->expectException(ParseException::class);
        $this->parser->parse($yaml);
    }

    public function testMultiLineStringLastResortParsing()
    {
        $yaml = <<<'EOT'
            test:
              You can have things that don't look like strings here
              true
              yes you can
            EOT;
        $expected = [
            'test' => 'You can have things that don\'t look like strings here true yes you can',
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));

        $yaml = <<<'EOT'
            a:
                b
                   c
            EOT;
        $expected = [
            'a' => 'b c',
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testMappingInASequence()
    {
        $this->expectException(ParseException::class);
        Yaml::parse(<<<'EOF'
            yaml:
              - array stuff
              hash: me
            EOF
        );
    }

    public function testScalarInSequence()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('missing colon');
        Yaml::parse(<<<'EOF'
            foo:
                - bar
            "missing colon"
                foo: bar
            EOF
        );
    }

    /**
     * > It is an error for two equal keys to appear in the same mapping node.
     * > In such a case the YAML processor may continue, ignoring the second
     * > "key: value" pair and issuing an appropriate warning. This strategy
     * > preserves a consistent information model for one-pass and random access
     * > applications.
     *
     * @see http://yaml.org/spec/1.2/spec.html#id2759572
     * @see http://yaml.org/spec/1.1/#id932806
     */
    public function testMappingDuplicateKeyBlock()
    {
        $input = <<<'EOD'
            parent:
                child: first
                child: duplicate
            parent:
                child: duplicate
                child: duplicate
            EOD;
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Duplicate key "child" detected');
        Yaml::parse($input);
    }

    public function testMappingDuplicateKeyFlow()
    {
        $input = <<<'EOD'
            parent: { child: first, child: duplicate }
            parent: { child: duplicate, child: duplicate }
            EOD;
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Duplicate key "child" detected');
        Yaml::parse($input);
    }

    #[DataProvider('getParseExceptionOnDuplicateData')]
    public function testParseExceptionOnDuplicate($input, $duplicateKey, $lineNumber)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('Duplicate key "%s" detected at line %d', $duplicateKey, $lineNumber));

        Yaml::parse($input);
    }

    public static function getParseExceptionOnDuplicateData()
    {
        $tests = [];

        $yaml = <<<EOD
            parent: { child: first, child: duplicate }
            EOD;
        $tests[] = [$yaml, 'child', 1];

        $yaml = <<<EOD
            parent:
              child: first,
              child: duplicate
            EOD;
        $tests[] = [$yaml, 'child', 3];

        $yaml = <<<EOD
            parent: { child: foo }
            parent: { child: bar }
            EOD;
        $tests[] = [$yaml, 'parent', 2];

        $yaml = <<<EOD
            parent: { child_mapping: { value: bar},  child_mapping: { value: bar} }
            EOD;
        $tests[] = [$yaml, 'child_mapping', 1];

        $yaml = <<<EOD
            parent:
              child_mapping:
                value: bar
              child_mapping:
                value: bar
            EOD;
        $tests[] = [$yaml, 'child_mapping', 4];

        $yaml = <<<EOD
            parent: { child_sequence: ['key1', 'key2', 'key3'],  child_sequence: ['key1', 'key2', 'key3'] }
            EOD;
        $tests[] = [$yaml, 'child_sequence', 1];

        $yaml = <<<EOD
            parent:
              child_sequence:
                - key1
                - key2
                - key3
              child_sequence:
                - key1
                - key2
                - key3
            EOD;
        $tests[] = [$yaml, 'child_sequence', 6];

        $tests[] = ["foo: 1\nfoo:\n\n", 'foo', 2];
        $tests[] = ["# comment\n\n---\nfoo: 1\nfoo: 2", 'foo', 5];

        return $tests;
    }

    public function testNullAsDuplicatedData()
    {
        $this->expectException(ParseException::class);

        $yaml = <<<EOD
            parent:
              child:
              child2:
              child:
            EOD;

        Yaml::parse($yaml);
    }

    public function testEmptyValue()
    {
        $input = <<<'EOF'
            hash:
            EOF;

        $this->assertSame(['hash' => null], Yaml::parse($input));
    }

    public function testLeadingCommentBlockIsIgnored()
    {
        $yaml = <<<'EOF'
            # comment 1
            # comment 2
            foo: bar
            EOF;

        $this->assertSame(['foo' => 'bar'], Yaml::parse($yaml));
    }

    public function testCommentAtTheRootIndent()
    {
        $this->assertSame([
            'services' => [
                'app.foo_service' => [
                    'class' => 'Foo',
                ],
                'app/bar_service' => [
                    'class' => 'Bar',
                ],
            ],
        ], Yaml::parse(<<<'EOF'
            # comment 1
            services:
            # comment 2
                # comment 3
                app.foo_service:
                    class: Foo
            # comment 4
                # comment 5
                app/bar_service:
                    class: Bar
            EOF
        ));
    }

    public function testStringBlockWithComments()
    {
        $this->assertSame(['content' => <<<'EOT'
            # comment 1
            header

                # comment 2
                <body>
                    <h1>title</h1>
                </body>

            footer # comment3
            EOT
        ], Yaml::parse(<<<'EOF'
            content: |
                # comment 1
                header

                    # comment 2
                    <body>
                        <h1>title</h1>
                    </body>

                footer # comment3
            EOF
        ));
    }

    public function testFoldedStringBlockWithComments()
    {
        $this->assertSame([['content' => <<<'EOT'
            # comment 1
            header

                # comment 2
                <body>
                    <h1>title</h1>
                </body>

            footer # comment3
            EOT
        ]], Yaml::parse(<<<'EOF'
            -
                content: |
                    # comment 1
                    header

                        # comment 2
                        <body>
                            <h1>title</h1>
                        </body>

                    footer # comment3
            EOF
        ));
    }

    public function testNestedFoldedStringBlockWithComments()
    {
        $this->assertSame([[
            'title' => 'some title',
            'content' => <<<'EOT'
                # comment 1
                header

                    # comment 2
                    <body>
                        <h1>title</h1>
                    </body>

                footer # comment3
                EOT,
        ]], Yaml::parse(<<<'EOF'
            -
                title: some title
                content: |
                    # comment 1
                    header

                        # comment 2
                        <body>
                            <h1>title</h1>
                        </body>

                    footer # comment3
            EOF
        ));
    }

    public function testReferenceResolvingInInlineStrings()
    {
        $this->assertSame([
            'var' => 'var-value',
            'scalar' => 'var-value',
            'list' => ['var-value'],
            'list_in_list' => [['var-value']],
            'map_in_list' => [['key' => 'var-value']],
            'embedded_mapping' => [['key' => 'var-value']],
            'map' => ['key' => 'var-value'],
            'list_in_map' => ['key' => ['var-value']],
            'map_in_map' => ['foo' => ['bar' => 'var-value']],
            'foo' => ['bar' => 'baz'],
            'bar' => ['foo' => 'baz'],
            'baz' => ['foo'],
            'foobar' => ['foo'],
        ], Yaml::parse(<<<'EOF'
            var:  &var var-value
            scalar: *var
            list: [ *var ]
            list_in_list: [[ *var ]]
            map_in_list: [ { key: *var } ]
            embedded_mapping: [ key: *var ]
            map: { key: *var }
            list_in_map: { key: [*var] }
            map_in_map: { foo: { bar: *var } }
            foo: { bar: &baz baz }
            bar: { foo: *baz }
            baz: [ &foo foo ]
            foobar: [ *foo ]
            EOF
        ));
    }

    public function testParseAliasFollowedByAComment()
    {
        $this->assertSame([
            'var' => 'var-value',
            'scalar' => 'var-value',
            'list' => ['var-value'],
            'map' => ['key' => 'var-value', 'other' => 'plain'],
        ], $this->parser->parse(<<<'EOF'
            var: &var var-value
            scalar: *var  # a comment
            list:
              - *var   # another comment
            map: { key: *var,  # a comment inside a flow collection
              other: plain }
            EOF
        ));
    }

    public function testYamlDirective()
    {
        $yaml = <<<'EOF'
            %YAML 1.2
            ---
            foo: 1
            bar: 2
            EOF;
        $this->assertSame(['foo' => 1, 'bar' => 2], $this->parser->parse($yaml));
    }

    public function testFloatKeys()
    {
        $yaml = <<<'EOF'
            foo:
                1.2: "bar"
                1.3: "baz"
            EOF;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Numeric keys are not supported. Quote your evaluable mapping keys instead');

        $this->parser->parse($yaml);
    }

    public function testBooleanKeys()
    {
        $yaml = <<<'EOF'
            true: foo
            false: bar
            EOF;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Non-string keys are not supported. Quote your evaluable mapping keys instead');

        $this->parser->parse($yaml);
    }

    public function testParseUnterminatedQuotedStringException()
    {
        $yaml = <<<'EOF'
            foo:
                bar: 'first line
                    second line
            '
            EOF;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unterminated quoted string');

        $this->parser->parse($yaml);
    }

    public function testUppercaseHexadecimalPrefixKeys()
    {
        $yaml = <<<'EOF'
            0X4D2: foo
            0x4D2: bar
            EOF;

        $this->assertSame(['0X4D2' => 'foo', 1234 => 'bar'], $this->parser->parse($yaml));
    }

    public function testExplicitStringCasting()
    {
        $yaml = <<<'EOF'
            '1.2': "bar"
            !!str 1.3: "baz"

            'true': foo
            !!str false: bar

            !!str null: 'null'
            '~': 'null'
            EOF;

        $expected = [
            '1.2' => 'bar',
            '1.3' => 'baz',
            'true' => 'foo',
            'false' => 'bar',
            'null' => 'null',
            '~' => 'null',
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testColonInMappingValueException()
    {
        $yaml = <<<'EOF'
            foo: bar: baz
            EOF;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('A colon cannot be used in an unquoted mapping value');

        $this->parser->parse($yaml);
    }

    public function testColonInMappingValueExceptionNotTriggeredByColonInComment()
    {
        $yaml = <<<'EOT'
            foo:
                bar: foobar # Note: a comment after a colon
            EOT;

        $this->assertSame(['foo' => ['bar' => 'foobar']], $this->parser->parse($yaml));
    }

    #[DataProvider('provideCommentsWithAColon')]
    public function testColonInACommentIsNotAMappingIndicator(string $yaml, string|array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideCommentsWithAColon(): iterable
    {
        yield 'block scalar in a sequence' => ["- | # note: bar\n  foo\n- >- # note: baz\n  foo", ["foo\n", 'foo']];
        yield 'last line of a multi-line scalar' => ["foo: bar\n  baz # note: qux", ['foo' => 'bar baz']];
        yield 'last line of a multi-line scalar that starts on its own line' => ["foo:\n  bar\n  baz #note: qux", ['foo' => 'bar baz']];
        yield 'last line of a multi-line root scalar' => ["foo\nbar\t# note: qux", 'foo bar'];
    }

    #[DataProvider('getCommentLikeStringInScalarBlockData')]
    public function testCommentLikeStringsAreNotStrippedInBlockScalars($yaml, $expectedParserResult)
    {
        $this->assertSame($expectedParserResult, $this->parser->parse($yaml));
    }

    public static function getCommentLikeStringInScalarBlockData()
    {
        $tests = [];

        $yaml = <<<'EOT'
            pages:
                -
                    title: some title
                    content: |
                        # comment 1
                        header

                            # comment 2
                            <body>
                                <h1>title</h1>
                            </body>

                        footer # comment3
            EOT;
        $expected = [
            'pages' => [
                [
                    'title' => 'some title',
                    'content' => <<<'EOT'
                        # comment 1
                        header

                            # comment 2
                            <body>
                                <h1>title</h1>
                            </body>

                        footer # comment3
                        EOT,
                ],
            ],
        ];
        $tests[] = [$yaml, $expected];

        $yaml = <<<'EOT'
            test: |
                foo
                # bar
                baz
            collection:
                - one: |
                    foo
                    # bar
                    baz
                - two: |
                    foo
                    # bar
                    baz
            EOT;
        $expected = [
            'test' => <<<'EOT'
                foo
                # bar
                baz

                EOT,
            'collection' => [
                [
                    'one' => <<<'EOT'
                        foo
                        # bar
                        baz

                        EOT,
                ],
                [
                    'two' => <<<'EOT'
                        foo
                        # bar
                        baz
                        EOT,
                ],
            ],
        ];
        $tests[] = [$yaml, $expected];

        $yaml = <<<'EOT'
            foo:
              bar:
                scalar-block: >
                  line1
                  line2>
              baz:
            # comment
                foobar: ~
            EOT;
        $expected = [
            'foo' => [
                'bar' => [
                    'scalar-block' => "line1 line2>\n",
                ],
                'baz' => [
                    'foobar' => null,
                ],
            ],
        ];
        $tests[] = [$yaml, $expected];

        $yaml = <<<'EOT'
            a:
                b: hello
            #    c: |
            #        first row
            #        second row
                d: hello
            EOT;
        $expected = [
            'a' => [
                'b' => 'hello',
                'd' => 'hello',
            ],
        ];
        $tests[] = [$yaml, $expected];

        return $tests;
    }

    public function testBlankLinesAreParsedAsNewLinesInFoldedBlocks()
    {
        $yaml = <<<'EOT'
            test: >
                <h2>A heading</h2>

                <ul>
                <li>a list</li>
                <li>may be a good example</li>
                </ul>
            EOT;

        $this->assertSame(
            [
                'test' => <<<'EOT'
                    <h2>A heading</h2>
                    <ul> <li>a list</li> <li>may be a good example</li> </ul>
                    EOT,
            ],
            $this->parser->parse($yaml)
        );
    }

    public function testAdditionallyIndentedLinesAreParsedAsNewLinesInFoldedBlocks()
    {
        $yaml = <<<'EOT'
            test: >
                <h2>A heading</h2>

                <ul>
                  <li>a list</li>
                  <li>may be a good example</li>
                </ul>
            EOT;

        $this->assertSame(
            [
                'test' => <<<'EOT'
                    <h2>A heading</h2>
                    <ul>
                      <li>a list</li>
                      <li>may be a good example</li>
                    </ul>
                    EOT,
            ],
            $this->parser->parse($yaml)
        );
    }

    #[DataProvider('getBinaryData')]
    public function testParseBinaryData($data)
    {
        $this->assertSame(['data' => 'Hello world'], $this->parser->parse($data));
    }

    public static function getBinaryData()
    {
        return [
            'enclosed with double quotes' => ['data: !!binary "SGVsbG8gd29ybGQ="'],
            'enclosed with single quotes' => ["data: !!binary 'SGVsbG8gd29ybGQ='"],
            'containing spaces' => ['data: !!binary  "SGVs bG8gd 29ybGQ="'],
            'in block scalar' => [
                <<<'EOT'
                    data: !!binary |
                        SGVsbG8gd29ybGQ=
                    EOT,
            ],
            'containing spaces in block scalar' => [
                <<<'EOT'
                    data: !!binary |
                        SGVs bG8gd 29ybGQ=
                    EOT,
            ],
        ];
    }

    #[DataProvider('getBinaryDataThatLooksLikeOtherScalars')]
    public function testParseBinaryDataThatLooksLikeOtherScalars(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function getBinaryDataThatLooksLikeOtherScalars(): iterable
    {
        yield 'mapping value' => ['data: !!binary true', ['data' => base64_decode('true')]];
        yield 'mapping value with a comment' => ['data: !!binary null # comment', ['data' => base64_decode('null')]];
        yield 'sequence items' => ["- !!binary null\n- !!binary 0x10", [base64_decode('null'), base64_decode('0x10')]];
        yield 'mapping key' => ['!!binary true: data', [base64_decode('true') => 'data']];
        yield 'flow sequence' => ['data: [!!binary true]', ['data' => [base64_decode('true')]]];
        yield 'flow mapping' => ['data: { a: !!binary 0x10 }', ['data' => ['a' => base64_decode('0x10')]]];
        yield 'multi-line plain scalar' => ["data: !!binary tr\n  ue", ['data' => base64_decode('true')]];
        yield 'double-quoted' => ['data: !!binary "true"', ['data' => base64_decode('true')]];
        yield 'multi-line single-quoted' => ["data: !!binary 'nu\n  ll'", ['data' => base64_decode('null')]];
        yield 'literal block scalar' => ["data: !!binary |\n  true", ['data' => base64_decode('true')]];
        yield 'folded block scalar' => ["data: !!binary >\n  nu\n  ll", ['data' => base64_decode('null')]];
    }

    #[DataProvider('getInvalidBinaryData')]
    public function testParseInvalidBinaryData($data, $expectedMessage)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches($expectedMessage);

        $this->parser->parse($data);
    }

    public static function getInvalidBinaryData()
    {
        return [
            'length not a multiple of four' => ['data: !!binary "SGVsbG8d29ybGQ="', '/The normalized base64 encoded data \(data without whitespace characters\) length must be a multiple of four \(\d+ bytes given\)/'],
            'invalid characters' => ['!!binary "SGVsbG8#d29ybGQ="', '/The base64 encoded data \(.*\) contains invalid characters/'],
            'too many equals characters' => ['data: !!binary "SGVsbG8gd29yb==="', '/The base64 encoded data \(.*\) contains invalid characters/'],
            'misplaced equals character' => ['data: !!binary "SGVsbG8gd29ybG=Q"', '/The base64 encoded data \(.*\) contains invalid characters/'],
            'not a number' => ['data: !!binary .nan', '/The base64 encoded data \(\.nan\) contains invalid characters/'],
            'length not a multiple of four in block scalar' => [
                <<<'EOT'
                    data: !!binary |
                        SGVsbG8d29ybGQ=
                    EOT,
                '/The normalized base64 encoded data \(data without whitespace characters\) length must be a multiple of four \(\d+ bytes given\)/',
            ],
            'invalid characters in block scalar' => [
                <<<'EOT'
                    data: !!binary |
                        SGVsbG8#d29ybGQ=
                    EOT,
                '/The base64 encoded data \(.*\) contains invalid characters/',
            ],
            'too many equals characters in block scalar' => [
                <<<'EOT'
                    data: !!binary |
                        SGVsbG8gd29yb===
                    EOT,
                '/The base64 encoded data \(.*\) contains invalid characters/',
            ],
            'misplaced equals character in block scalar' => [
                <<<'EOT'
                    data: !!binary |
                        SGVsbG8gd29ybG=Q
                    EOT,
                '/The base64 encoded data \(.*\) contains invalid characters/',
            ],
        ];
    }

    public function testParseEmptyBinaryData()
    {
        $this->assertSame(['data' => '', 'foo' => 'bar'], $this->parser->parse("data: !!binary ''\nfoo: bar"));
        $this->assertSame(['data' => '', 'foo' => 'bar'], $this->parser->parse("data: !!binary |\nfoo: bar"));
    }

    public function testBuiltInTagsWithoutValue()
    {
        $this->assertSame(['a' => '', 'b' => ''], $this->parser->parse("a: !!str\nb: !!binary"));
        $this->assertSame(['', 1], $this->parser->parse("- !!str\n- 1"));
        $this->assertSame(['', 1], $this->parser->parse('[!!str , 1]'));
    }

    public function testParseDateWithSubseconds()
    {
        $yaml = <<<'EOT'
            date: 2002-12-14T01:23:45.670000Z
            EOT;

        $this->assertSameData(['date' => 1039829025.67], $this->parser->parse($yaml));
    }

    public function testParseDateAsMappingValue()
    {
        $yaml = <<<'EOT'
            date: 2002-12-14
            EOT;
        $expectedDate = (new \DateTimeImmutable())
            ->setTimeZone(new \DateTimeZone('UTC'))
            ->setDate(2002, 12, 14)
            ->setTime(0, 0, 0);

        $this->assertSameData(['date' => $expectedDate], $this->parser->parse($yaml, Yaml::PARSE_DATETIME));
    }

    #[DataProvider('getDateTimeAsStringTests')]
    public function testParseDateTimeAsString(string $yaml, mixed $expected)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_DATETIME_AS_STRING));
    }

    public static function getDateTimeAsStringTests(): iterable
    {
        yield 'root scalar' => ['2002-12-14', '2002-12-14'];
        yield 'multi-line root scalar' => ["2002-12-14\n01:23:45", '2002-12-14 01:23:45'];
        yield 'mapping value' => ['date: 2002-12-14', ['date' => '2002-12-14']];
        yield 'multi-line mapping value' => ["date: 2002-12-14\n  01:23:45", ['date' => '2002-12-14 01:23:45']];
        yield 'date and time separated by a space' => ['date: 2002-12-14 01:23:45', ['date' => '2002-12-14 01:23:45']];
        yield 'date and time with a fraction and a time zone' => ['date: 2002-12-14t01:23:45.670 -5', ['date' => '2002-12-14t01:23:45.670 -5']];
        yield 'date that does not exist' => ['date: 2002-02-30', ['date' => '2002-02-30']];
        yield 'sequence item' => ['- 2002-12-14', ['2002-12-14']];
        yield 'flow sequence' => ['[2002-12-14, 2002-12-15]', ['2002-12-14', '2002-12-15']];
        yield 'flow mapping value' => ['{date: 2002-12-14}', ['date' => '2002-12-14']];
        yield 'flow mapping key' => ['{2002-12-14: foo}', ['2002-12-14' => 'foo']];
        yield 'block mapping key' => ['2002-12-14: foo', ['2002-12-14' => 'foo']];
        yield 'aliased value' => ["a: &date 2002-12-14\nb: *date", ['a' => '2002-12-14', 'b' => '2002-12-14']];
        yield 'alias as a block mapping key' => ["a: &date 2002-12-14\n*date : foo", ['a' => '2002-12-14', '2002-12-14' => 'foo']];
    }

    public function testParseDateTimeAsStringCannotBeUsedWithParseDateTime()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The Yaml::PARSE_DATETIME and Yaml::PARSE_DATETIME_AS_STRING flags cannot be used together.');

        $this->parser->parse('date: 2002-12-14', Yaml::PARSE_DATETIME | Yaml::PARSE_DATETIME_AS_STRING);
    }

    #[DataProvider('parserThrowsExceptionWithCorrectLineNumberProvider')]
    public function testParserThrowsExceptionWithCorrectLineNumber($lineNumber, $yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('Unexpected characters near "," at line %d (near "bar: "123",").', $lineNumber));

        $this->parser->parse($yaml);
    }

    public static function parserThrowsExceptionWithCorrectLineNumberProvider()
    {
        return [
            [
                4,
                <<<'YAML'
                    foo:
                        -
                            # bar
                            bar: "123",
                    YAML,
            ],
            [
                5,
                <<<'YAML'
                    foo:
                        -
                            # bar
                            # bar
                            bar: "123",
                    YAML,
            ],
            [
                8,
                <<<'YAML'
                    foo:
                        -
                            # foobar
                            baz: 123
                    bar:
                        -
                            # bar
                            bar: "123",
                    YAML,
            ],
            [
                10,
                <<<'YAML'
                    foo:
                        -
                            # foobar
                            # foobar
                            baz: 123
                    bar:
                        -
                            # bar
                            # bar
                            bar: "123",
                    YAML,
            ],
        ];
    }

    public function testParseMultiLineQuotedString()
    {
        $yaml = <<<EOT
            foo: "bar
              baz
               foobar
            foo"
            bar: baz
            EOT;

        $this->assertSame(['foo' => 'bar baz foobar foo', 'bar' => 'baz'], $this->parser->parse($yaml));
    }

    #[DataProvider('quotedScalarsFollowedByUnexpectedCharactersProvider')]
    public function testQuotedScalarFollowedByUnexpectedCharacters(string $yaml, string $expectedMessage)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->parser->parse($yaml);
    }

    public static function quotedScalarsFollowedByUnexpectedCharactersProvider(): iterable
    {
        yield 'same line' => ['"foo" bar', 'Unexpected characters near " bar" at line 1 (near ""foo" bar").'];
        yield 'single quoted' => ["'foo' bar", 'Unexpected characters near " bar" at line 1 (near "\'foo\' bar").'];
        yield 'next line' => ["\"foo\"\nbar: baz", 'Unexpected characters near "bar: baz" at line 2 (near "bar: baz").'];
        yield 'nested block' => ["key:\n  'foo'\n  bar: baz", 'Unexpected characters near "bar: baz" at line 3 (near "bar: baz").'];
        yield 'multi-line quoted scalar' => ["key:\n  \"foo\n  bar\" baz", 'Unexpected characters near " baz" at line 3 (near "bar" baz").'];
        yield 'zero' => ['"foo"0', 'Unexpected characters near "0" at line 1 (near ""foo"0").'];
        yield 'zero in a mapping' => ['key: "foo"0', 'Unexpected characters near "0" at line 1 (near "key: "foo"0").'];
    }

    #[DataProvider('quotedScalarsFollowedByCommentsProvider')]
    public function testQuotedScalarFollowedByComments(string $yaml, string|array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function quotedScalarsFollowedByCommentsProvider(): iterable
    {
        yield 'comments' => ["\"foo\" # bar\n# baz\n", 'foo'];
        yield 'nested block' => ["key:\n  'foo' # bar\n\n  # baz\nqux: quux", ['key' => 'foo', 'qux' => 'quux']];
        yield 'multi-line quoted scalar' => ["key:\n  \"foo\n  bar\" # baz\nqux: quux", ['key' => 'foo bar', 'qux' => 'quux']];
        yield 'blank line with a tab' => ["key:\n  \"foo\"\n  \t\nqux: quux", ['key' => 'foo', 'qux' => 'quux']];
    }

    public function testMultiLineQuotedStringWithTrailingBackslash()
    {
        $yaml = <<<YAML
            foobar:
                "foo\
                bar"
            YAML;

        $this->assertSame(['foobar' => 'foobar'], $this->parser->parse($yaml));
    }

    public function testCommentCharactersInMultiLineQuotedStrings()
    {
        $yaml = <<<YAML
            foo:
                foobar: 'foo
                  #bar'
                bar: baz
            YAML;
        $expected = [
            'foo' => [
                'foobar' => 'foo #bar',
                'bar' => 'baz',
            ],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    #[TestWith(["- foo: 'bar\n    #123'\n- foo: baz", [['foo' => 'bar #123'], ['foo' => 'baz']]])]
    #[TestWith(["- foo: \"bar\n    #123\"\n- foo: baz", [['foo' => 'bar #123'], ['foo' => 'baz']]])]
    #[TestWith(["- foo: \"bar \\\n    #123\"", [['foo' => 'bar #123']]])]
    #[TestWith(["- foo: &ref 'it''s\n\n    #123'\n- foo: *ref", [['foo' => "it's\n#123"], ['foo' => "it's\n#123"]]])]
    #[TestWith(["- foo: 'bar'\n    # 'comment'\n- foo: baz", [['foo' => 'bar'], ['foo' => 'baz']]])]
    public function testCommentCharactersInMultiLineQuotedStringsInSequences(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testBlankLinesInQuotedMultiLineString()
    {
        $yaml = <<<YAML
            foobar: 'foo

                bar'
            YAML;
        $expected = [
            'foobar' => "foo\nbar",
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testEscapedQuoteInQuotedMultiLineString()
    {
        $yaml = <<<YAML
            foobar: "foo
                \\"bar\\"
                baz"
            YAML;
        $expected = [
            'foobar' => 'foo "bar" baz',
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testBackslashInQuotedMultiLineString()
    {
        $yaml = <<<YAML
            foobar: "foo
                bar\\\\"
            YAML;
        $expected = [
            'foobar' => 'foo bar\\',
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testTrailingBackslashesBeforeNewlineInQuotedMultiLineString()
    {
        $yaml = <<<YAML
            foobar: "foo\\\\
                bar"
            YAML;

        $this->assertSame(['foobar' => 'foo\\ bar'], $this->parser->parse($yaml));
    }

    public function testTrailingBackslashInSingleQuotedMultiLineString()
    {
        $yaml = <<<YAML
            foobar: 'foo\\
                bar'
            YAML;

        $this->assertSame(['foobar' => 'foo\\ bar'], $this->parser->parse($yaml));
    }

    public function testTrailingBackslashInTaggedQuotedMultiLineString()
    {
        $yaml = <<<'YAML'
            double:
                !!str "foo\
                bar\\
                baz\

                qux"
            single:
                !!str 'foo\
                bar'
            YAML;

        $this->assertSame(['double' => "foobar\\ baz\nqux", 'single' => 'foo\ bar'], $this->parser->parse($yaml));
    }

    public function testTrailingBackslashInUnquotedMultiLineString()
    {
        $yaml = <<<YAML
            foobar:
                foo\\
                bar\\

                baz
            YAML;

        $this->assertSame(['foobar' => "foo\\ bar\\\nbaz"], $this->parser->parse($yaml));
    }

    #[DataProvider('foldedQuotedStringsProvider')]
    public function testWhiteSpaceIsFoldedInMultiLineQuotedString(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function foldedQuotedStringsProvider()
    {
        return [
            'double-quoted, trailing spaces' => [
                "key: \"foo   \n  bar\"",
                ['key' => 'foo bar'],
            ],
            'double-quoted, trailing and leading tab' => [
                "key: \"foo\t \n \tbar\"",
                ['key' => 'foo bar'],
            ],
            'single-quoted, trailing spaces' => [
                "key: 'foo   \n  bar'",
                ['key' => 'foo bar'],
            ],
            'single-quoted, trailing and leading tab' => [
                "key: 'foo\t \n \tbar'",
                ['key' => 'foo bar'],
            ],
            'double-quoted, empty line' => [
                "key: \"a  \n\n  b\"",
                ['key' => "a\nb"],
            ],
            'single-quoted, empty line' => [
                "key: 'a  \n\n  b'",
                ['key' => "a\nb"],
            ],
            'double-quoted, line of spaces and tabs' => [
                "key: \"a\n \t \n  b\"",
                ['key' => "a\nb"],
            ],
            'single-quoted, line of tabs' => [
                "key: 'a\n  \t\n  b'",
                ['key' => "a\nb"],
            ],
            'double-quoted, escaped trailing space' => [
                "key: \"foo\\ \n  bar\"",
                ['key' => 'foo  bar'],
            ],
            'double-quoted, escaped trailing tab' => [
                "key: \"foo\\\t\n  bar\"",
                ['key' => "foo\t bar"],
            ],
            'double-quoted, tab escape sequence' => [
                "key: \"foo\\t\n bar\"",
                ['key' => "foo\t bar"],
            ],
            'double-quoted, escaped line break' => [
                "key: \"foo\\\n  bar\"",
                ['key' => 'foobar'],
            ],
            'double-quoted, white space before an escaped line break' => [
                "key: \"foo  \\\n  bar\"",
                ['key' => 'foo  bar'],
            ],
            'double-quoted, single line' => [
                'key: "foo   bar"',
                ['key' => 'foo   bar'],
            ],
            'single-quoted, single line' => [
                "key: 'foo   bar'",
                ['key' => 'foo   bar'],
            ],
        ];
    }

    #[DataProvider('taggedMultiLineQuotedStringsProvider')]
    public function testParseTaggedMultiLineQuotedString(string $yaml, array $expected)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function taggedMultiLineQuotedStringsProvider(): iterable
    {
        yield 'escaped line break' => [
            "key: !!str \"foo\\\n  bar\"",
            ['key' => 'foobar'],
        ];
        yield 'escaped line break in binary data' => [
            "key: !!binary \"SGVsbG8g\\\n  d29ybGQ=\"",
            ['key' => 'Hello world'],
        ];
        yield 'colon' => [
            "key: !foo \"foo\n  bar: baz\"",
            ['key' => new TaggedValue('foo', 'foo bar: baz')],
        ];
        yield 'comment character' => [
            "key: !foo 'foo\n  # bar'\nbar: baz",
            ['key' => new TaggedValue('foo', 'foo # bar'), 'bar' => 'baz'],
        ];
        yield 'anchored' => [
            "key: &a !!str \"foo\\\n  bar\"\nbar: *a",
            ['key' => 'foobar', 'bar' => 'foobar'],
        ];
        yield 'colon in a sequence item' => [
            "- !foo \"foo\n  bar: baz\"",
            [new TaggedValue('foo', 'foo bar: baz')],
        ];
        yield 'comment character in a sequence item' => [
            "- !!str 'foo\n  # bar'\n- baz",
            ['foo # bar', 'baz'],
        ];
        yield 'escaped line break in a flow sequence' => [
            "key: [!!str \"foo\\\n  bar\", !foo 'baz\n  # qux']",
            ['key' => ['foobar', new TaggedValue('foo', 'baz # qux')]],
        ];
    }

    #[DataProvider('taggedQuotedStringsProvider')]
    public function testParseTaggedQuotedString(string $yaml, array $expected)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function taggedQuotedStringsProvider(): iterable
    {
        yield 'comment character' => [
            "key: !!str 'foo #bar'",
            ['key' => 'foo #bar'],
        ];
        yield 'comment character in a sequence item' => [
            '- !!str "foo #bar" # comment',
            ['foo #bar'],
        ];
        yield 'comment character in a flow sequence' => [
            "key: [!!str 'foo #bar', !foo \"foo #bar\"]",
            ['key' => ['foo #bar', new TaggedValue('foo', 'foo #bar')]],
        ];
        yield 'comma in a flow sequence' => [
            "key: [!!str 'foo, bar', !!str 'foo] bar']",
            ['key' => ['foo, bar', 'foo] bar']],
        ];
        yield 'comma in a flow mapping' => [
            "key: {foo: !!str 'foo, bar', bar: !!str 'foo} bar'}",
            ['key' => ['foo' => 'foo, bar', 'bar' => 'foo} bar']],
        ];
        yield 'several spaces after the tag' => [
            "key: !!str  \"foo\"\nbar: !foo  'bar'",
            ['key' => 'foo', 'bar' => new TaggedValue('foo', 'bar')],
        ];
        yield 'tab after the tag' => [
            "key: !!str\t\"foo\"\nbar: !foo\t'bar'",
            ['key' => 'foo', 'bar' => new TaggedValue('foo', 'bar')],
        ];
        yield 'tab after the tag in a sequence item' => [
            "- !!str\t\"foo\"\n- !foo\t'bar'",
            ['foo', new TaggedValue('foo', 'bar')],
        ];
        yield 'tab after the tag in a flow sequence' => [
            "key: [!!str\t\"foo\", !foo\t'bar']",
            ['key' => ['foo', new TaggedValue('foo', 'bar')]],
        ];
    }

    #[DataProvider('wrappedUnquotedStringsProvider')]
    public function testWrappedUnquotedStringWithMultipleSpacesInValue(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function wrappedUnquotedStringsProvider()
    {
        return [
            'mapping' => [
                '{ foo: bar  bar, fiz: cat      cat }',
                [
                    'foo' => 'bar  bar',
                    'fiz' => 'cat      cat',
                ],
            ],
            'sequence' => [
                '[ bar  bar, cat      cat ]',
                [
                    'bar  bar',
                    'cat      cat',
                ],
            ],
        ];
    }

    public function testParseMultiLineUnquotedString()
    {
        $yaml = <<<EOT
            foo: bar
              baz
               foobar
              foo
            bar: baz
            EOT;

        $this->assertSame(['foo' => 'bar baz foobar foo', 'bar' => 'baz'], $this->parser->parse($yaml));
    }

    #[DataProvider('getUnquotedMultilineScalarHandlesCommentsAndBlanksData')]
    public function testUnquotedMultilineScalarHandlesCommentsAndBlanks(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function getUnquotedMultilineScalarHandlesCommentsAndBlanksData()
    {
        yield 'comments interspersed stops scalar' => [
            <<<YAML
                key: unquoted
                  # this comment terminates
                another_key: works
                YAML,
            [
                'key' => 'unquoted',
                'another_key' => 'works',
            ],
        ];

        yield 'only comments' => [
            <<<YAML
                key: unquoted
                  # this comment should be ignored
                  # another comment
                another_key: works
                YAML,
            [
                'key' => 'unquoted',
                'another_key' => 'works',
            ],
        ];

        yield 'blank lines are preserved and comment stops scalar' => [
            <<<YAML
                key: unquoted
                  next line

                  # this comment terminates the scalar
                another_key: works
                YAML,
            [
                'key' => 'unquoted next line',
                'another_key' => 'works',
            ],
        ];

        yield 'comment at end' => [
            <<<YAML
                key: unquoted
                  next line
                  # comment at end
                another_key: works
                YAML,
            [
                'key' => 'unquoted next line',
                'another_key' => 'works',
            ],
        ];
    }

    public function testUnquotedMultilineScalarThrowsOnOrphanedLineAfterComment()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unable to parse at line 3 (near "  next line")');

        $yaml = <<<YAML
            key: unquoted
              # this comment terminates
              next line
            another_key: works
            YAML;

        $this->parser->parse($yaml);
    }

    public function testUnquotedMultilineScalarWithBlankLines()
    {
        $yaml = <<<YAML
            foo:
              line 1

              line 2
            YAML;
        $this->assertSame(['foo' => "line 1\nline 2"], $this->parser->parse($yaml));
    }

    #[DataProvider('provideUnquotedMultilineScalarsStartingOnTheKeyLineWithEmptyLines')]
    public function testUnquotedMultilineScalarStartingOnTheKeyLineWithEmptyLines(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideUnquotedMultilineScalarsStartingOnTheKeyLineWithEmptyLines(): iterable
    {
        yield 'mapping value' => [
            ['foo' => "line 1\nline 2", 'bar' => 1],
            "foo: line 1\n\n  line 2\nbar: 1",
        ];

        yield 'sequence item' => [
            ["line 1\nline 2", 'x'],
            "- line 1\n\n  line 2\n- x",
        ];

        yield 'nested mapping value' => [
            ['foo' => ['bar' => "line 1\nline 2", 'baz' => 1]],
            "foo:\n  bar: line 1\n\n    line 2\n  baz: 1",
        ];

        yield 'two empty lines' => [
            ['foo' => "line 1\n\nline 2"],
            "foo: line 1\n\n\n  line 2",
        ];

        yield 'empty lines after the scalar' => [
            ['foo' => 'line 1 line 2', 'bar' => 1],
            "foo: line 1\n  line 2\n\n\nbar: 1",
        ];
    }

    #[DataProvider('provideInvalidYamlFiles')]
    public function testLineNumberInException(int $expectedLine, string $yaml, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);
        $this->expectExceptionMessage(\sprintf('at line %d', $expectedLine));

        $this->parser->parse($yaml);
    }

    public static function provideInvalidYamlFiles(): iterable
    {
        yield 'invalid_nested_under_scalar' => [
            4,
            <<<YAML
                en:
                  NONAMESPACE: Include Entity without Namespace
                  Invalid: Foo
                    About: 'About us'
                    - Invalid
                YAML,
            'Unable to parse',
        ];

        yield 'invalid_nested_under_scalar_with_trailing_newlines' => [
            4,
            <<<YAML
                en:
                  NONAMESPACE: Include Entity without Namespace
                  Invalid: Foo
                    About: 'About us'
                    - Invalid


                YAML,
            'Unable to parse',
        ];

        yield 'colon_in_unquoted_value' => [
            2,
            <<<YAML
                foo: bar
                  baz: qux
                YAML,
            'A colon cannot be used in an unquoted mapping value',
        ];

        yield 'colon_in_unquoted_value_multiline' => [
            2,
            <<<YAML
                foo:
                  bar
                  baz: qux
                YAML,
            'Mapping values are not allowed in multi-line blocks',
        ];

        yield 'invalid_indentation_in_sequence_nested_under_sequence_item' => [
            4,
            <<<YAML
                - foo:
                    bar:
                      - a: 1
                       - b: 2
                YAML,
            'Unable to parse',
        ];

        yield 'invalid_indentation_in_sequence_nested_under_merge_key' => [
            8,
            <<<YAML
                base:
                  a: 1
                foo:
                  <<:
                    b: 2
                    c:
                      - x: 1
                       - y: 2
                YAML,
            'Unable to parse',
        ];

        yield 'colon_in_unquoted_value_followed_by_empty_lines' => [
            1,
            <<<YAML
                foo: bar: baz


                qux: 1
                YAML,
            'A colon cannot be used in an unquoted mapping value',
        ];

        yield 'duplicate_key_followed_by_an_empty_line_and_a_comment' => [
            2,
            <<<YAML
                foo: bar
                foo: baz

                  # comment
                qux: 1
                YAML,
            'Duplicate key "foo" detected',
        ];
    }

    #[DataProvider('unquotedStringWithTrailingComment')]
    public function testParseMultiLineUnquotedStringWithTrailingComment(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function unquotedStringWithTrailingComment()
    {
        return [
            'comment after comma' => [
                <<<'YAML'
                    {
                        foo: 3, # comment
                        bar: 3
                    }
                    YAML,
                ['foo' => 3, 'bar' => 3],
            ],
            'comment after space' => [
                <<<'YAML'
                    {
                        foo: 3 # comment
                    }
                    YAML,
                ['foo' => 3],
            ],
            'comment after space, but missing space after #' => [
                <<<'YAML'
                    {
                        foo: 3 #comment
                    }
                    YAML,
                ['foo' => 3],
            ],
            'comment after tab' => [
                <<<YAML
                    {
                        foo: 3\t# comment
                    }
                    YAML,
                ['foo' => 3],
            ],
            'comment after tab, but missing space after #' => [
                <<<YAML
                    {
                        foo: 3\t#comment
                    }
                    YAML,
                ['foo' => 3],
            ],
            '# in mapping value' => [
                <<<'YAML'
                    {
                        foo: example.com/#about
                    }
                    YAML,
                ['foo' => 'example.com/#about'],
            ],
        ];
    }

    #[DataProvider('escapedQuotationCharactersInQuotedStrings')]
    public function testParseQuotedStringContainingEscapedQuotationCharacters(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function escapedQuotationCharactersInQuotedStrings()
    {
        return [
            'single quoted string' => [
                <<<YAML
                    entries:
                     - message: 'No emails received before timeout - Address: ''test@testemail.company.com''
                           Keyword: ''Your Order confirmation'' ttl: 50'
                       outcome: failed
                    YAML,
                [
                    'entries' => [
                        [
                            'message' => 'No emails received before timeout - Address: \'test@testemail.company.com\' Keyword: \'Your Order confirmation\' ttl: 50',
                            'outcome' => 'failed',
                        ],
                    ],
                ],
            ],
            'double quoted string' => [
                <<<YAML
                    entries:
                     - message: "No emails received before timeout - Address: \"test@testemail.company.com\"
                           Keyword: \"Your Order confirmation\" ttl: 50"
                       outcome: failed
                    YAML,
                [
                    'entries' => [
                        [
                            'message' => 'No emails received before timeout - Address: "test@testemail.company.com" Keyword: "Your Order confirmation" ttl: 50',
                            'outcome' => 'failed',
                        ],
                    ],
                ],
            ],
        ];
    }

    public function testBackslashInSingleQuotedString()
    {
        $this->assertSame(['foo' => 'bar\\'], $this->parser->parse("foo: 'bar\'"));
    }

    public function testParseMultiLineString()
    {
        $this->assertSame("foo bar\nbaz", $this->parser->parse("foo\nbar\n\nbaz"));
    }

    #[DataProvider('multiLineStringWithIndentedLinesProvider')]
    public function testParseMultiLineStringWithIndentedLines(mixed $expected, string $yaml)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function multiLineStringWithIndentedLinesProvider(): iterable
    {
        yield 'indented line' => ['foo bar baz', "foo\n  bar\nbaz"];
        yield 'empty line' => ["foo\nbar baz", "foo\n\n bar \n  baz"];
        yield 'dash' => ['foo - bar', "foo\n  - bar"];
        yield 'tagged' => [new TaggedValue('foo', 'bar baz'), "!foo bar\n  baz"];
    }

    #[DataProvider('multiLineStringWithFlagsProvider')]
    public function testParseMultiLineStringWithFlags($expected, string $yaml, int $flags)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, $flags));
    }

    public static function multiLineStringWithFlagsProvider(): iterable
    {
        yield 'PARSE_DATETIME' => [new \DateTimeImmutable('2002-12-14 01:23:45', new \DateTimeZone('UTC')), "2002-12-14\n01:23:45", Yaml::PARSE_DATETIME];
        yield 'PARSE_CUSTOM_TAGS' => [new TaggedValue('foo', 'bar baz'), "!foo bar\nbaz", Yaml::PARSE_CUSTOM_TAGS];
        yield 'PARSE_OBJECT' => [(object) ['a' => 'foo bar'], "!php/object 'O:8:\"stdClass\":1:{s:1:\"a\";s:7:\"foo\nbar\";}'", Yaml::PARSE_OBJECT];
    }

    public function testParseMultiLineStringWithInvalidType()
    {
        $this->expectException(ParseException::class);

        $this->parser->parse("!php/object 'O:8:\"stdClass\":1:{s:1:\"a\";s:7:\"foo\nbar\";}'", Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    }

    #[DataProvider('multiLineDataProvider')]
    public function testParseMultiLineMappingValue($yaml, $expected, $parseError)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function multiLineDataProvider()
    {
        $tests = [];

        $yaml = <<<'EOF'
            foo:
            - bar:
                one

                two
                three
            EOF;
        $expected = [
            'foo' => [
                [
                    'bar' => "one\ntwo three",
                ],
            ],
        ];

        $tests[] = [$yaml, $expected, false];

        $yaml = <<<'EOF'
            bar
            "foo"
            EOF;
        $expected = 'bar "foo"';

        $tests[] = [$yaml, $expected, false];

        $yaml = <<<'EOF'
            bar
            "foo
            EOF;
        $expected = 'bar "foo';

        $tests[] = [$yaml, $expected, false];

        $yaml = <<<'EOF'
            bar

            'foo'
            EOF;
        $expected = "bar\n'foo'";

        $tests[] = [$yaml, $expected, false];

        $yaml = <<<'EOF'
            bar

            foo'
            EOF;
        $expected = "bar\nfoo'";

        $tests[] = [$yaml, $expected, false];

        return $tests;
    }

    #[DataProvider('inlineNotationSpanningMultipleLinesProvider')]
    public function testInlineNotationSpanningMultipleLines($expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function inlineNotationSpanningMultipleLinesProvider(): array
    {
        return [
            'mapping' => [
                ['foo' => 'bar', 'bar' => 'baz'],
                <<<YAML
                    {
                        'foo': 'bar',
                        'bar': 'baz'
                    }
                    YAML,
            ],
            'mapping with unquoted strings and values' => [
                ['foo' => 'bar', 'bar' => 'baz'],
                <<<YAML
                    {
                        foo: bar,
                        bar: baz
                    }
                    YAML,
            ],
            'sequence' => [
                ['foo', 'bar'],
                <<<YAML
                    [
                        'foo',
                        'bar'
                    ]
                    YAML,
            ],
            'sequence with unquoted items' => [
                ['foo', 'bar'],
                <<<YAML
                    [
                        foo,
                        bar
                    ]
                    YAML,
            ],
            'nested mapping terminating at end of line' => [
                [
                    'foo' => [
                        'bar' => 'foobar',
                    ],
                ],
                <<<YAML
                    { foo: { bar: foobar }
                    }
                    YAML,
            ],
            'nested sequence terminating at end of line' => [
                [
                    'foo',
                    [
                        'bar',
                        'baz',
                    ],
                ],
                <<<YAML
                    [ foo, [bar, baz]
                    ]
                    YAML,
            ],
            'nested sequence spanning multiple lines' => [
                [
                    ['entry1', []],
                    ['entry2'],
                ],
                <<<YAML
                    [
                        ['entry1', {}],
                        ['entry2']
                    ]
                    YAML,
            ],
            'sequence nested in mapping' => [
                ['foo' => ['bar', 'foobar'], 'bar' => ['baz']],
                <<<YAML
                    {
                        'foo': ['bar', 'foobar'],
                        'bar': ['baz']
                    }
                    YAML,
            ],
            'sequence spanning multiple lines nested in mapping' => [
                [
                    'foobar' => [
                        'foo',
                        'bar',
                        'baz',
                    ],
                ],
                <<<YAML
                    foobar: [foo,
                        bar,
                        baz
                    ]
                    YAML,
            ],
            'sequence spanning multiple lines nested in mapping with a following mapping' => [
                [
                    'foobar' => [
                        'foo',
                        'bar',
                    ],
                    'bar' => 'baz',
                ],
                <<<YAML
                    foobar: [
                        foo,
                        bar,
                    ]
                    bar: baz
                    YAML,
            ],
            'nested sequence nested in mapping starting on the same line' => [
                [
                    'foo' => [
                        'foobar',
                        [
                            'bar',
                            'baz',
                        ],
                    ],
                ],
                <<<YAML
                    foo: [foobar, [
                        bar,
                        baz
                    ]]
                    YAML,
            ],
            'nested sequence nested in mapping starting on the following line' => [
                [
                    'foo' => [
                        'foobar',
                        [
                            'bar',
                            'baz',
                        ],
                    ],
                ],
                <<<YAML
                    foo: [foobar,
                        [
                            bar,
                            baz
                    ]]
                    YAML,
            ],
            'mapping nested in sequence' => [
                ['foo', ['bar' => 'baz']],
                <<<YAML
                    [
                        'foo',
                        {
                            'bar': 'baz'
                        }
                    ]
                    YAML,
            ],
            'mapping spanning multiple lines nested in sequence' => [
                [
                    [
                        'foo' => 'bar',
                        'bar' => 'baz',
                    ],
                ],
                <<<YAML
                    - {
                        foo: bar,
                        bar: baz
                    }
                    YAML,
            ],
            'nested mapping nested in sequence starting on the same line' => [
                [
                    [
                        'foo' => [
                            'bar' => 'foobar',
                        ],
                        'bar' => 'baz',
                    ],
                ],
                <<<YAML
                    - { foo: {
                            bar: foobar
                        },
                        bar: baz
                    }
                    YAML,
            ],
            'nested mapping nested in sequence starting on the following line' => [
                [
                    [
                        'foo' => [
                            'bar' => 'foobar',
                        ],
                        'bar' => 'baz',
                    ],
                ],
                <<<YAML
                    - { foo:
                        {
                            bar: foobar
                        },
                        bar: baz
                    }
                    YAML,
            ],
            'single quoted multi-line string' => [
                "foo\nbar",
                <<<YAML
                    'foo

                    bar'
                    YAML,
            ],
            'double quoted multi-line string' => [
                "foo\nbar",
                <<<YAML
                    'foo

                    bar'
                    YAML,
            ],
            'single-quoted multi-line mapping value' => [
                ['foo' => "bar\nbaz"],
                <<<YAML
                    foo: 'bar

                    baz'
                    YAML,
            ],
            'mixed mapping with inline notation having separated lines' => [
                [
                    'map' => [
                        'key' => 'value',
                        'a' => 'b',
                    ],
                    'param' => 'some',
                ],
                <<<YAML
                    map: {
                        key: "value",
                        a: "b"
                    }
                    param: "some"
                    YAML,
            ],
            'mixed mapping with inline notation on one line' => [
                [
                    'map' => [
                        'key' => 'value',
                        'a' => 'b',
                    ],
                    'param' => 'some',
                ],
                <<<YAML
                    map: {key: "value", a: "b"}
                    param: "some"
                    YAML,
            ],
            'mixed mapping with inline notation on one line with a comment' => [
                [
                    'map' => [
                        'key' => 'value',
                        'a' => 'b',
                    ],
                    'param' => 'some',
                ],
                <<<YAML
                    map: {key: "value", a: "b"} # comment
                    param: "some"
                    YAML,
            ],
            'mixed mapping with inline notation having separated lines with comments' => [
                [
                    'map' => [
                        'key' => 'value',
                        'a' => 'b',
                    ],
                    'param' => 'some',
                ],
                <<<YAML
                    map: {  # a comment
                        key: "value",  # another comment
                        a: "b"
                    }
                    param: "some"
                    YAML,
            ],
            'mixed mapping with compact inline notation on one line' => [
                [
                    'map' => [
                        'key' => 'value',
                        'a' => 'b',
                    ],
                    'param' => 'some',
                ],
                <<<YAML
                    map: {key: "value",
                    a: "b"}
                    param: "some"
                    YAML,
            ],
            'nested collections containing strings with bracket chars' => [
                [
                    [']'],
                    ['}'],
                    ['ba[r'],
                    ['[ba]r'],
                    ['bar]'],
                    ['foo' => 'bar{'],
                    ['foo' => 'b{ar}'],
                    ['foo' => 'bar}'],
                ],
                <<<YAML
                    [
                        [
                            "]"
                        ],
                        [
                            "}"
                        ],
                        [
                            "ba[r"
                        ],
                        [
                            '[ba]r'
                        ],
                        [
                            "bar]"
                        ],
                        {
                            foo: "bar{"
                        },
                        {
                            foo: "b{ar}"
                        },
                        {
                            foo: 'bar}'
                        }
                    ]
                    YAML,
            ],
            'escaped characters in quoted strings' => [
                [
                    ['te"st'],
                    ['test'],
                    ["te'st"],
                    ['te"st]'],
                    ['te"st'],
                    ['test'],
                    ["te'st"],
                    ['te"st]'],
                ],
                <<<YAML
                    [
                        ["te\"st"],["test"],['te''st'],["te\"st]"],
                        ["te\"st"],
                        ["test"],
                        ['te''st'],
                        ["te\"st]"]
                    ]
                    YAML,
            ],
        ];
    }

    public function testRootLevelInlineMappingFollowedByMoreContentIsInvalid()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unable to parse at line 2 (near "foobar").');

        $yaml = <<<YAML
            { foo: bar }
            foobar
            YAML;

        $this->parser->parse($yaml);
    }

    public function testInlineMappingFollowedByMoreContentIsInvalid()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected token "baz" at line 1 (near "{ foo: bar } baz").');

        $yaml = <<<YAML
            { foo: bar } baz
            YAML;

        $this->parser->parse($yaml);
    }

    public function testInlineSequenceFollowedByMoreContentIsInvalid()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected token ",bar," at line 1 (near "[\'foo\'],bar,").');

        $yaml = <<<YAML
            ['foo'],bar,
            YAML;

        $this->parser->parse($yaml);
    }

    public function testTaggedInlineMapping()
    {
        $this->assertSameData(new TaggedValue('foo', ['foo' => 'bar']), $this->parser->parse('!foo {foo: bar}', Yaml::PARSE_CUSTOM_TAGS));
    }

    public function testInvalidInlineSequenceContainingStringWithEscapedQuotationCharacter()
    {
        $this->expectException(ParseException::class);

        $this->parser->parse('["\\"]');
    }

    #[DataProvider('taggedValuesProvider')]
    public function testCustomTagSupport($expected, $yaml)
    {
        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function taggedValuesProvider()
    {
        return [
            'scalars' => [
                [
                    'foo' => new TaggedValue('inline', 'bar'),
                    'quz' => new TaggedValue('long', 'this is a long text'),
                ],
                <<<YAML
                    foo: !inline bar
                    quz: !long >
                      this is a long
                      text
                    YAML,
            ],
            'sequences' => [
                [new TaggedValue('foo', ['yaml']), new TaggedValue('quz', ['bar'])],
                <<<YAML
                    - !foo
                        - yaml
                    - !quz [bar]
                    YAML,
            ],
            'mappings' => [
                new TaggedValue('foo', ['foo' => new TaggedValue('quz', ['bar']), 'quz' => new TaggedValue('foo', ['quz' => 'bar'])]),
                <<<YAML
                    !foo
                    foo: !quz [bar]
                    quz: !foo
                       quz: bar
                    YAML,
            ],
            'inline' => [
                [new TaggedValue('foo', ['foo', 'bar']), new TaggedValue('quz', ['foo' => 'bar', 'quz' => new TaggedValue('bar', ['one' => 'bar'])])],
                <<<YAML
                    - !foo [foo, bar]
                    - !quz {foo: bar, quz: !bar {one: bar}}
                    YAML,
            ],
            'spaces-around-tag-value-in-sequence' => [
                [new TaggedValue('foo', 'bar')],
                '[ !foo bar ]',
            ],
            'with-comments' => [
                [
                    [new TaggedValue('foo', ['foo', 'baz'])],
                ],
                <<<YAML
                    - [!foo [
                        foo,
                        baz
                        #bar
                      ]]
                    YAML,
            ],
            'with-comments-trailing-comma' => [
                [
                    [new TaggedValue('foo', ['foo', 'baz'])],
                ],
                <<<YAML
                    - [!foo [
                        foo,
                        baz,
                        #bar
                      ]]
                    YAML,
            ],
        ];
    }

    public function testNonSpecificTagSupport()
    {
        $this->assertSame(12, $this->parser->parse('! 12'));
    }

    public function testCustomTagsDisabled()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Tags support is not enabled. Enable the "Yaml::PARSE_CUSTOM_TAGS" flag to use "!iterator" at line 1 (near "!iterator [foo]").');
        $this->parser->parse('!iterator [foo]');
    }

    public function testUnsupportedTagWithScalar()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Tags support is not enabled. Enable the "Yaml::PARSE_CUSTOM_TAGS" flag to use "!iterator" at line 1 (near "!iterator foo").');
        $this->parser->parse('!iterator foo');
    }

    public function testUnsupportedBuiltInTagWithScalar()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The string "!!iterator foo" could not be parsed as it uses an unsupported built-in tag at line 1 (near "!!iterator foo").');
        $this->parser->parse('!!iterator foo');
    }

    public function testExceptionWhenUsingUnsupportedBuiltInTags()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The built-in tag "!!foo" is not implemented at line 1 (near "!!foo").');
        $this->parser->parse('!!foo');
    }

    public function testComplexMappingThrowsParseException()
    {
        $yaml = <<<YAML
            ? "1"
            :
              name: végétalien
            YAML;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Complex mappings are not supported at line 1 (near "? "1"").');

        $this->parser->parse($yaml);
    }

    public function testComplexMappingNestedInMappingThrowsParseException()
    {
        $yaml = <<<YAML
            diet:
              ? "1"
              :
                name: végétalien
            YAML;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Complex mappings are not supported at line 2 (near "? "1"").');

        $this->parser->parse($yaml);
    }

    public function testComplexMappingNestedInSequenceThrowsParseException()
    {
        $yaml = <<<YAML
            - ? "1"
              :
                name: végétalien
            YAML;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Complex mappings are not supported at line 1 (near "- ? "1"").');

        $this->parser->parse($yaml);
    }

    public function testParsingIniThrowsException()
    {
        $ini = <<<INI
            [parameters]
              foo = bar
              bar = %foo%
            INI;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unable to parse at line 2 (near "  foo = bar").');

        $this->parser->parse($ini);
    }

    private static function loadTestsFromFixtureFiles($testsFile)
    {
        $parser = new Parser();

        $tests = [];
        $files = $parser->parseFile(__DIR__.'/Fixtures/'.$testsFile);
        foreach ($files as $file) {
            $yamls = file_get_contents(__DIR__.'/Fixtures/'.$file.'.yml');

            // split YAMLs documents
            foreach (preg_split('/^---( %YAML\:1\.0)?/m', $yamls) as $yaml) {
                if (!$yaml) {
                    continue;
                }

                $test = $parser->parse($yaml);
                if (isset($test['todo']) && $test['todo']) {
                    // TODO
                } else {
                    eval('$expected = '.trim($test['php']).';');

                    $tests[] = [var_export($expected, true), $test['yaml'], $test['test']];
                }
            }
        }

        return $tests;
    }

    public function testCanParseVeryLongValue()
    {
        $longStringWithSpaces = str_repeat('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxx ', 20000);
        $trickyVal = ['x' => $longStringWithSpaces];

        $yamlString = Yaml::dump($trickyVal);
        $arrayFromYaml = $this->parser->parse($yamlString);

        $this->assertSame($trickyVal, $arrayFromYaml);
    }

    public function testParserCleansUpReferencesBetweenRuns()
    {
        $yaml = <<<YAML
            foo: &foo
                baz: foobar
            bar:
                <<: *foo
            YAML;
        $this->parser->parse($yaml);

        $yaml = <<<YAML
            bar:
                <<: *foo
            YAML;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Reference "foo" does not exist at line 2');

        $this->parser->parse($yaml);
    }

    public function testPhpConstantTagMappingKey()
    {
        $yaml = <<<YAML
            transitions:
                !php/const 'Symfony\Component\Yaml\Tests\B::FOO':
                    from:
                        - !php/const 'Symfony\Component\Yaml\Tests\B::BAR'
                    to: !php/const 'Symfony\Component\Yaml\Tests\B::BAZ'
            YAML;
        $expected = [
            'transitions' => [
                'foo' => [
                    'from' => [
                        'bar',
                    ],
                    'to' => 'baz',
                ],
            ],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml, Yaml::PARSE_CONSTANT));
    }

    public function testWrongPhpConstantSyntax()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Missing value for tag "php/const:App\Kernel::SEMART_VERSION" at line 1 (near "!php/const:App\Kernel::SEMART_VERSION").');

        $this->parser->parse('!php/const:App\Kernel::SEMART_VERSION', Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_CONSTANT);
    }

    public function testPhpConstantTagMappingAsScalarKey()
    {
        $yaml = <<<YAML
            map1:
              - foo: 'value_0'
                !php/const 'Symfony\Component\Yaml\Tests\B::BAR': 'value_1'
            map2:
              - !php/const 'Symfony\Component\Yaml\Tests\B::FOO': 'value_0'
                bar: 'value_1'
            YAML;
        $this->assertSame([
            'map1' => [['foo' => 'value_0', 'bar' => 'value_1']],
            'map2' => [['foo' => 'value_0', 'bar' => 'value_1']],
        ], $this->parser->parse($yaml, Yaml::PARSE_CONSTANT));
    }

    public function testTagMappingAsScalarKey()
    {
        $yaml = <<<YAML
            map1:
              - !!str 0: 'value_0'
                !!str 1: 'value_1'
            YAML;
        $this->assertSame([
            'map1' => [['0' => 'value_0', '1' => 'value_1']],
        ], $this->parser->parse($yaml));
    }

    public function testPhpConstantTagFlowMappingKeyUsesTheConstantValueAsIs()
    {
        $yaml = '{!php/const Symfony\Component\Yaml\Tests\B::TRUE_STRING: a, !php/const Symfony\Component\Yaml\Tests\B::ALIAS_STRING: b, !php/const Symfony\Component\Yaml\Tests\B::MERGE_KEY: {c: d}}';

        $this->assertSame(['true' => 'a', '*foo' => 'b', '<<' => ['c' => 'd']], $this->parser->parse($yaml, Yaml::PARSE_CONSTANT));
    }

    public function testMergeKeysWhenMappingsAreParsedAsObjects()
    {
        $yaml = <<<YAML
            foo: &FOO
                bar: 1
            bar: &BAR
                baz: 2
                <<: *FOO
            baz:
                baz_foo: 3
                <<:
                    baz_bar: 4
            foobar:
                bar: ~
                <<: [*FOO, *BAR]
            YAML;
        $expected = (object) [
            'foo' => (object) [
                'bar' => 1,
            ],
            'bar' => (object) [
                'baz' => 2,
                'bar' => 1,
            ],
            'baz' => (object) [
                'baz_foo' => 3,
                'baz_bar' => 4,
            ],
            'foobar' => (object) [
                'bar' => null,
                'baz' => 2,
            ],
        ];

        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP));
    }

    public function testMergeKeysInFlowMappingsWhenMappingsAreParsedAsObjects()
    {
        $yaml = <<<YAML
            foo: &FOO { bar: 1 }
            bar: &BAR { baz: 2, <<: *FOO }
            baz: { baz_foo: 3, <<: { baz_bar: 4 } }
            foobar: { bar: ~, <<: [*FOO, *BAR] }
            YAML;
        $expected = (object) [
            'foo' => (object) [
                'bar' => 1,
            ],
            'bar' => (object) [
                'baz' => 2,
                'bar' => 1,
            ],
            'baz' => (object) [
                'baz_foo' => 3,
                'baz_bar' => 4,
            ],
            'foobar' => (object) [
                'bar' => null,
                'baz' => 2,
            ],
        ];

        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP));
    }

    public function testKeyStartingWithNulByteThrowsParseExceptionWhenMappingsAreParsedAsObjects()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Mapping keys starting with a NUL byte are not supported with the "Yaml::PARSE_OBJECT_FOR_MAP" flag at line 2 (near ""\0": 1").');

        $this->parser->parse("foo: 1\n\"\\0\": 1\n", Yaml::PARSE_OBJECT_FOR_MAP);
    }

    public function testFilenamesAreParsedAsStringsWithoutFlag()
    {
        $file = __DIR__.'/Fixtures/index.yml';

        $this->assertSame($file, $this->parser->parse($file));
    }

    public function testParseFile()
    {
        $this->assertIsArray($this->parser->parseFile(__DIR__.'/Fixtures/index.yml'));
    }

    public function testParsingNonExistentFilesThrowsException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('#^File ".+/Fixtures/nonexistent.yml" does not exist\.$#');
        $this->parser->parseFile(__DIR__.'/Fixtures/nonexistent.yml');
    }

    public function testParsingNotReadableFilesThrowsException()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('chmod is not supported on Windows');
        }

        if (!getenv('USER') || 'root' === getenv('USER')) {
            $this->markTestSkipped('This test will fail if run under superuser');
        }

        $file = sys_get_temp_dir().'/sf_yaml_'.hash('xxh32', __FILE__).'.yml';
        touch($file);
        chmod($file, 0o200);

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('File "%s" cannot be read.', $file));

        try {
            $this->parser->parseFile($file);
        } finally {
            unlink($file);
        }
    }

    public function testParseReferencesOnMergeKeys()
    {
        $yaml = <<<YAML
            mergekeyrefdef:
                a: foo
                <<: &quux
                    b: bar
                    c: baz
            mergekeyderef:
                d: quux
                <<: *quux
            YAML;
        $expected = [
            'mergekeyrefdef' => [
                'a' => 'foo',
                'b' => 'bar',
                'c' => 'baz',
            ],
            'mergekeyderef' => [
                'd' => 'quux',
                'b' => 'bar',
                'c' => 'baz',
            ],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    #[DataProvider('provideMergeKeyWithAnchoredScalarBlock')]
    public function testMergeKeyWithAnchoredScalarBlockThrowsParseException(string $yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('YAML merge keys used with a scalar value instead of an array');

        $this->parser->parse($yaml);
    }

    public static function provideMergeKeyWithAnchoredScalarBlock(): iterable
    {
        yield 'string' => ["<<: &a\n  foo\n"];
        yield 'integer' => ["<<: &a\n  5\n"];
        yield 'null' => ["<<: &a\n  ~\n"];
        yield 'nested' => ["a:\n  <<: &r\n    just text\n"];
    }

    public function testParseQuotedMergeKeyAsRegularKey()
    {
        $this->assertSame([
            'base' => ['a' => 'foo'],
            'derived' => ['<<' => ['a' => 'foo'], 'b' => 'bar'],
            'scalar' => ['<<' => 'foo'],
            'tagged' => ['<<' => 'foo'],
        ], $this->parser->parse(<<<'EOF'
            base: &base
                a: foo
            derived:
                '<<': *base
                b: bar
            scalar:
                "<<": foo
            tagged:
                !!str <<: foo
            EOF
        ));
    }

    public function testParseAnchoredMergeKeyAfterQuotedMergeKey()
    {
        $this->assertSame(['<<' => 'foo', 'a' => 'bar', 'b' => 'baz'], $this->parser->parse(<<<'EOF'
            '<<': foo
            <<: &anchor
                a: bar
            b: baz
            EOF
        ));
    }

    public function testParseMergeKeyAliasFollowedByAComment()
    {
        $this->assertSame([
            'base' => ['a' => 'foo'],
            'derived' => ['a' => 'foo', 'b' => 'bar'],
        ], $this->parser->parse(<<<'EOF'
            base: &base
                a: foo
            derived:
                <<: *base # a comment
                b: bar
            EOF
        ));
    }

    public function testParseMergeKeyFollowedByATab()
    {
        $this->assertSame([
            'base' => ['a' => 'foo'],
            'derived' => ['a' => 'foo', 'b' => 'bar'],
        ], $this->parser->parse(<<<EOF
            base: &base
                a: foo
            derived:
                <<\t: *base
                b: bar
            EOF
        ));
    }

    #[DataProvider('provideFlowCollectionsFollowedByATab')]
    public function testParseFlowCollectionFollowedByATab(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideFlowCollectionsFollowedByATab(): iterable
    {
        yield 'comment after a sequence' => [['a' => ['b'], 'c' => 'd'], "a: [b]\t# comment\nc: d"];
        yield 'comment after a mapping' => [[['a' => 'b'], 'c'], "- {a: b} \t # comment\n- c"];
        yield 'comment after a multi-line sequence' => [['a' => ['b', 'c']], "a: [\n    b,\n    c\n]\t# comment"];
        yield 'comment after a root collection' => [['a' => 'b'], "{a: b}\t# comment"];
        yield 'trailing tab' => [['a' => ['b'], 'c' => 'd'], "a: [b]\t\nc: d"];
    }

    public function testParseMergeKeyWithSequenceOfTaggedValuesThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Merge items must be arrays');

        $this->parser->parse("<<:\n  - !foo bar\n", Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testParseMergeKeyWithSequenceStartingWithNullThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Merge items must be arrays');

        $this->parser->parse("<<:\n  - ~\n  - {a: b}\n");
    }

    public function testParseMergeKeyWithFlowSequenceStartingWithNullThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Merge items must be arrays');

        $this->parser->parse("<<: [~, {a: b}]\n");
    }

    public function testParseMergeKeyWithMappingThatHasZeroAsKey()
    {
        $this->assertSame([0 => 'a', 'b' => 'c'], $this->parser->parse("<<: {0: a}\nb: c\n"));
        $this->assertSame([0 => ['a' => 'b']], $this->parser->parse("<<:\n  0: {a: b}\n"));
    }

    public function testParseReferencesOnMergeKeysWithMappingsParsedAsObjects()
    {
        $yaml = <<<YAML
            mergekeyrefdef:
                a: foo
                <<: &quux
                    b: bar
                    c: baz
            mergekeyderef:
                d: quux
                <<: *quux
            YAML;
        $expected = (object) [
            'mergekeyrefdef' => (object) [
                'a' => 'foo',
                'b' => 'bar',
                'c' => 'baz',
            ],
            'mergekeyderef' => (object) [
                'd' => 'quux',
                'b' => 'bar',
                'c' => 'baz',
            ],
        ];

        $this->assertSameData($expected, $this->parser->parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP));
    }

    public function testEvalRefException()
    {
        $yaml = <<<EOE
            foo: { bar: &foo { a: Steve, <<: *foo } }
            EOE;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Reference "foo" does not exist');

        $this->parser->parse($yaml);
    }

    #[DataProvider('circularReferenceProvider')]
    public function testDetectCircularReferences($yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Circular reference [foo, bar, foo] detected');
        $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
    }

    public static function circularReferenceProvider()
    {
        $tests = [];

        $yaml = <<<YAML
            foo:
                - &foo
                  - &bar
                    bar: foobar
                    baz: *foo
            YAML;
        $tests['sequence'] = [$yaml];

        $yaml = <<<YAML
            foo: &foo
                bar: &bar
                    foobar: baz
                    baz: *foo
            YAML;
        $tests['mapping'] = [$yaml];

        $yaml = <<<YAML
            foo: &foo
                bar: &bar
                    foobar: baz
                    <<: *foo
            YAML;
        $tests['mapping with merge key'] = [$yaml];

        return $tests;
    }

    public function testBlockScalarArray()
    {
        $yaml = <<<'YAML'
            anyOf:
              - $ref: >-
                  #/string/bar
            anyOfMultiline:
              - $ref: >-
                  #/string/bar
                  second line
            nested:
              anyOf:
                - $ref: >-
                    #/string/bar
            YAML;
        $expected = [
            'anyOf' => [
                0 => [
                    '$ref' => '#/string/bar',
                ],
            ],
            'anyOfMultiline' => [
                0 => [
                    '$ref' => '#/string/bar second line',
                ],
            ],
            'nested' => [
                'anyOf' => [
                    0 => [
                        '$ref' => '#/string/bar',
                    ],
                ],
            ],
        ];

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testBlockScalarKeepsTrailingNewlineWhenNestedInSequenceItem()
    {
        $yaml = <<<'YAML'
            - foo:
                bar: |
                  text
            - second
            YAML;

        $this->assertSame([['foo' => ['bar' => "text\n"]], 'second'], $this->parser->parse($yaml));
    }

    public function testBlockScalarKeepsTrailingNewlineAfterLeadingComments()
    {
        $yaml = <<<'YAML'
            # comment 1
            # comment 2
            foo:
              bar: |
                text
            z: 2
            YAML;

        $this->assertSame(['foo' => ['bar' => "text\n"], 'z' => 2], $this->parser->parse($yaml));
    }

    public function testBlockScalarsInCompactNestedCollections()
    {
        $this->assertSame([['a' => "\n"], 'b'], $this->parser->parse("- a: |+\n\n- b"));
        $this->assertSame([['a' => "# c\n"], 'b'], $this->parser->parse("- a: |\n    # c\n- b"));
        $this->assertSame([['a' => ''], 'b'], $this->parser->parse("- a: |+\n- b"));
        $this->assertSame([["t\n\n"], 'b'], $this->parser->parse("- - |+\n    t\n\n- b"));
        $this->assertSame([['t  ']], $this->parser->parse("- - |\n    t  "));
        $this->assertSame([[''], 'b'], $this->parser->parse("- - |+\n- b"));
    }

    public function testBlockScalarKeepsTrailingNewlineWhenNestedInMergeKey()
    {
        $yaml = <<<'YAML'
            base:
              a: 1
            foo:
              <<:
                bar: |
                  text
            z: 2
            YAML;

        $this->assertSame(['base' => ['a' => 1], 'foo' => ['bar' => "text\n"], 'z' => 2], $this->parser->parse($yaml));
    }

    #[DataProvider('indentedMappingData')]
    public function testParseIndentedMappings($yaml, $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function indentedMappingData()
    {
        $tests = [];

        $yaml = <<<YAML
            foo:
              - bar: "foobar"
                # A comment
                baz: "foobaz"
            YAML;
        $expected = [
            'foo' => [
                [
                    'bar' => 'foobar',
                    'baz' => 'foobaz',
                ],
            ],
        ];
        $tests['comment line is first line in indented block'] = [$yaml, $expected];

        $yaml = <<<YAML
            foo:
                - bar:
                    # comment
                    baz: [1, 2, 3]
            YAML;
        $expected = [
            'foo' => [
                [
                    'bar' => [
                        'baz' => [1, 2, 3],
                    ],
                ],
            ],
        ];
        $tests['mapping value on new line starting with a comment line'] = [$yaml, $expected];

        $yaml = <<<YAML
            foo:
              -
                bar: foobar
            YAML;
        $expected = [
            'foo' => [
                [
                    'bar' => 'foobar',
                ],
            ],
        ];
        $tests['mapping in sequence starting on a new line'] = [$yaml, $expected];

        $yaml = <<<YAML
            foo:

                bar: baz
            YAML;
        $expected = [
            'foo' => [
                'bar' => 'baz',
            ],
        ];
        $tests['blank line at the beginning of an indented mapping value'] = [$yaml, $expected];

        return $tests;
    }

    public function testMultiLineComment()
    {
        $yaml = <<<YAML
            parameters:
                abc

            # Comment
            YAML;

        $this->assertSame(['parameters' => 'abc'], $this->parser->parse($yaml));
    }

    public function testParseValueWithModifiers()
    {
        $yaml = <<<YAML
            parameters:
                abc: |+5 # plus five spaces indent
                     one
                     two
                     three
                     four
                     five
            YAML;
        $this->assertSame(
            [
                'parameters' => [
                    'abc' => implode("\n", ['one', 'two', 'three', 'four', 'five']),
                ],
            ],
            $this->parser->parse($yaml)
        );
    }

    public function testParseValueWithNegativeModifiers()
    {
        $yaml = <<<YAML
            parameters:
                abc: |-3 # minus
                   one
                   two
                   three
                   four
                   five
            YAML;
        $this->assertSame(
            [
                'parameters' => [
                    'abc' => implode("\n", ['one', 'two', 'three', 'four', 'five']),
                ],
            ],
            $this->parser->parse($yaml)
        );
    }

    public function testThrowExceptionIfInvalidAdditionalClosingTagOccurs()
    {
        $yaml = '{
            "object": {
                    "array": [
                        "a",
                        "b",
                        "c"
                    ]
                ],
            }
        }';

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed unquoted YAML string at line 8 (near "                ],").');

        $this->parser->parse($yaml);
    }

    public function testWhitespaceAtEndOfLine()
    {
        $yaml = "\nfoo:\n    arguments: [ '@bar' ]  \n";
        $this->assertSame(
            [
                'foo' => [
                    'arguments' => ['@bar'],
                ],
            ],
            $this->parser->parse($yaml)
        );

        $yaml = "\nfoo:\n    bar: {} \n";
        $this->assertSame(
            [
                'foo' => [
                    'bar' => [],
                ],
            ],
            $this->parser->parse($yaml)
        );

        $this->assertSame(
            [
                'foo' => 'bar',
                'foobar' => 'baz',
            ],
            $this->parser->parse("foo: 'bar' \nfoobar: baz")
        );
    }

    /**
     * This is a regression test for a bug where a YAML block with a nested multiline string using | was parsed without
     * a trailing \n when a shorter YAML document was parsed before.
     *
     * When a shorter document was parsed before, the nested string did not have a \n at the end of the string, because
     * the Parser thought it was the end of the file, even though it is not.
     */
    public function testParsingMultipleDocuments()
    {
        $shortDocument = 'foo: bar';
        $longDocument = <<<YAML
            a:
                b: |
                    row
                    row2
            c: d
            YAML;

        // The first parsing set and fixed the totalNumberOfLines in the Parser before, so parsing the short document here
        // to reproduce the issue. If the issue would not have been fixed, the next assertion will fail
        $this->parser->parse($shortDocument);

        // After the total number of lines has been reset the result will be the same as if a new parser was used
        // (before, there was no \n after row2)
        $this->assertSame(['a' => ['b' => "row\nrow2\n"], 'c' => 'd'], $this->parser->parse($longDocument));
    }

    public function testParseIdeographicSpaces()
    {
        $expected = <<<YAML
            unquoted: \u{3000}
            quoted: '\u{3000}'
            within_string: 'a　b'
            regular_space: 'a b'
            YAML;
        $this->assertSame([
            'unquoted' => '　',
            'quoted' => '　',
            'within_string' => 'a　b',
            'regular_space' => 'a b',
        ], $this->parser->parse($expected));
    }

    public function testSkipBlankLines()
    {
        $this->assertSame(['foo' => [null]], (new Parser())->parse("foo:\n-\n\n"));
    }

    public function testParseRejectsDocumentsThatExceedTheDefaultNestingDepth()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Maximum nesting depth');

        $yaml = "root:\n";
        for ($i = 1; $i <= Parser::DEFAULT_MAX_NESTING_LEVEL + 1; ++$i) {
            $yaml .= str_repeat('  ', $i).\sprintf("level%d:\n", $i);
        }

        $this->parser->parse($yaml);
    }

    public function testParseRejectsUnterminatedInlineSequencesThatExceedTheNestingDepth()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Maximum nesting depth of 128 exceeded');

        $this->parser->parse(str_repeat('[', Parser::DEFAULT_MAX_NESTING_LEVEL + 1));
    }

    public function testParseRejectsUnterminatedInlineMappingsThatExceedTheNestingDepth()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Maximum nesting depth of 128 exceeded');

        $this->parser->parse(str_repeat('{', Parser::DEFAULT_MAX_NESTING_LEVEL + 1));
    }

    public function testParseAcceptsInlineSequencesAtTheNestingDepth()
    {
        $expected = [];
        for ($i = 1; $i < Parser::DEFAULT_MAX_NESTING_LEVEL; ++$i) {
            $expected = [$expected];
        }

        $yaml = str_repeat('[', Parser::DEFAULT_MAX_NESTING_LEVEL).str_repeat(']', Parser::DEFAULT_MAX_NESTING_LEVEL);

        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public function testParseRejectsDocumentsThatExceedTheConfiguredCollectionAliasLimit()
    {
        $parser = new Parser(Parser::DEFAULT_MAX_NESTING_LEVEL, 5);

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Maximum number of collection aliases');

        $yaml = <<<YAML
            a0: &a0 [foo]
            a1: &a1 [*a0, *a0, *a0]
            payload: [*a1, *a1, *a1]
            YAML;

        $parser->parse($yaml);
    }

    public function testParseCountsTaggedValueCollectionAliases()
    {
        $parser = new Parser(Parser::DEFAULT_MAX_NESTING_LEVEL, 2);

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Maximum number of collection aliases');

        $yaml = <<<YAML
            a: &a !my_tag [foo, bar]
            b: *a
            c: *a
            d: *a
            YAML;

        $parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testParseAcceptsScalarAliasesWithoutCountingThem()
    {
        $parser = new Parser(Parser::DEFAULT_MAX_NESTING_LEVEL, 1);

        $yaml = <<<YAML
            anchor: &val scalar_value
            a: *val
            b: *val
            c: *val
            d: *val
            YAML;

        $result = $parser->parse($yaml);

        $this->assertSame('scalar_value', $result['a']);
        $this->assertSame('scalar_value', $result['d']);
    }

    public function testParseAcceptsLargeCollectionAliasedOnce()
    {
        $items = implode(', ', \array_map(static fn ($i) => "item$i", range(1, 500)));
        $yaml = <<<YAML
            defaults: &defaults [$items]
            a: *defaults
            YAML;

        $result = $this->parser->parse($yaml);

        $this->assertCount(500, $result['a']);
    }

    public function testParseRejectsBlockAliasesWhenDisabled()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Aliases are disabled');

        $yaml = <<<YAML
            defaults: &defaults [foo, bar]
            a: *defaults
            YAML;

        $this->parser->parse($yaml, Yaml::PARSE_EXCEPTION_ON_ALIAS);
    }

    public function testParseRejectsInlineAliasesWhenDisabled()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Aliases are disabled');

        $yaml = <<<YAML
            defaults: &defaults [foo, bar]
            a: [*defaults]
            YAML;

        $this->parser->parse($yaml, Yaml::PARSE_EXCEPTION_ON_ALIAS);
    }

    #[DataProvider('provideChainedCollectionAliases')]
    public function testParseRejectsCollectionAliasesThatExpandToTooManyNodes(string $yaml, int $flags = 0)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Maximum number of nodes expanded by collection aliases');

        $this->parser->parse($yaml, $flags);
    }

    public static function provideChainedCollectionAliases(): iterable
    {
        $flowSequences = "a0: &a0 [x]\n";
        $blockSequences = "a0: &a0\n    - x\n";
        $nextLineAnchors = "a0:\n    &a0\n    - x\n";
        $flowMappings = "a0: &a0 {x: 1}\n";
        $mergeKeys = "a0: &a0 {x: 1}\n";
        $taggedSequences = "a0: &a0 !t [x]\n";
        $inlineMapping = 'root: {a0: &a0 [x]';
        $inlineSequence = 'root: [&a0 [x]';

        for ($i = 1; $i <= 40; ++$i) {
            $flowSequences .= "a$i: &a$i [*a".($i - 1).', *a'.($i - 1)."]\n";
            $blockSequences .= "a$i: &a$i\n    - *a".($i - 1)."\n    - *a".($i - 1)."\n";
            $nextLineAnchors .= "a$i:\n    &a$i\n    - *a".($i - 1)."\n    - *a".($i - 1)."\n";
            $flowMappings .= "a$i: &a$i {x: *a".($i - 1).', y: *a'.($i - 1)."}\n";
            $mergeKeys .= "a$i: &a$i\n    <<: *a".($i - 1)."\n    k$i: *a".($i - 1)."\n";
            $taggedSequences .= "a$i: &a$i !t [*a".($i - 1).', *a'.($i - 1)."]\n";
            $inlineMapping .= ", a$i: &a$i [*a".($i - 1).', *a'.($i - 1).']';
            $inlineSequence .= ", &a$i [*a".($i - 1).', *a'.($i - 1).']';
        }

        yield 'flow sequences' => [$flowSequences.'items: *a40'];
        yield 'block sequences' => [$blockSequences.'items: *a40'];
        yield 'block sequences with the anchor on the next line' => [$nextLineAnchors.'items: *a40'];
        yield 'flow mappings' => [$flowMappings.'items: *a40'];
        yield 'flow mappings as objects' => [$flowMappings.'items: *a40', Yaml::PARSE_OBJECT_FOR_MAP];
        yield 'merge keys' => [$mergeKeys.'items: *a40'];
        yield 'tagged sequences' => [$taggedSequences.'items: *a40', Yaml::PARSE_CUSTOM_TAGS];
        yield 'anchors inside a flow mapping' => [$inlineMapping.', items: *a40}'];
        yield 'anchors inside a flow sequence' => [$inlineSequence.', *a40]'];
    }

    public function testParseAcceptsLargeCollectionAliasedManyTimes()
    {
        $items = implode(', ', \array_map(static fn ($i) => "item$i", range(1, 500)));
        $yaml = "defaults: &defaults [$items]\n";

        for ($i = 0; $i < Parser::DEFAULT_MAX_ALIASES_FOR_COLLECTIONS; ++$i) {
            $yaml .= "a$i: *defaults\n";
        }

        $result = $this->parser->parse($yaml);

        $this->assertCount(500, $result['a'.(Parser::DEFAULT_MAX_ALIASES_FOR_COLLECTIONS - 1)]);
    }

    public function testParseHandlesLargeYamlHeaders()
    {
        $yaml = '%YAML:'.str_repeat('1', 100000)."\nfoo: bar\n";

        $this->assertSame(['foo' => 'bar'], $this->parser->parse($yaml));
    }

    public function testParseHandlesLargeLeadingComments()
    {
        $yaml = '#'.str_repeat('comment', 20000)."\nfoo: bar\n";

        $this->assertSame(['foo' => 'bar'], $this->parser->parse($yaml));
    }

    public function testParseHandlesLargeDocumentMarkers()
    {
        $yaml = '--- # '.str_repeat('header', 20000)."\nfoo: bar\n...   ";

        $this->assertSame(['foo' => 'bar'], $this->parser->parse($yaml));
    }

    #[DataProvider('provideLinesWithLongRunsOfSpaces')]
    public function testParseLinesWithLongRunsOfSpaces($expected, string $yaml)
    {
        // patterns that scan a run of spaces once per character of the run exceed a low limit
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame($expected, $this->parser->parse($yaml));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    #[DataProvider('provideBlockScalarsWithManyBlankLines')]
    public function testParseBlockScalarsWithManyBlankLines(string $expected, string $yaml)
    {
        // a pattern that scans the run of newlines once per newline exceeds a low limit
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame(['k' => $expected], $this->parser->parse($yaml));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public static function provideBlockScalarsWithManyBlankLines(): iterable
    {
        $newlines = str_repeat("\n", 20000);

        yield 'literal' => ["a\n".$newlines."b\n", "k: |\n  a\n".$newlines."  b\n"];
        yield 'literal at the end of the document' => ["a\n".$newlines.'b', "k: |\n  a\n".$newlines.'  b'];
        yield 'literal with strip chomping' => ["a\n".$newlines.'b', "k: |-\n  a\n".$newlines."  b\n"];
        yield 'folded' => ['a'.$newlines."b\n", "k: >\n  a\n".$newlines."  b\n"];
        yield 'folded with strip chomping' => ['a'.$newlines.'b', "k: >-\n  a\n".$newlines."  b\n"];
    }

    #[DataProvider('provideEmptySequenceItemsFollowedByBlankOrCommentLines')]
    public function testParseEmptySequenceItemsFollowedByBlankOrCommentLines(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideEmptySequenceItemsFollowedByBlankOrCommentLines(): iterable
    {
        yield 'blank line' => [[null, 'x'], "-\n\n- x"];
        yield 'comment line' => [[null, 'x'], "-\n# comment\n- x"];
        yield 'line of spaces' => [[null, 'x'], "- \n  \n- x"];
        yield 'anchor' => [[null, 'x'], "- &a\n\n- x"];
        yield 'nested sequence' => [[[null, 'x']], "-\n  -\n\n  - x"];
        yield 'indented sequence is nested' => [[['x']], "-\n\n  - x"];
        yield 'many items' => [array_merge(array_fill(0, 300, null), ['x']), str_repeat("-\n\n", 300).'- x'];
    }

    public static function provideLinesWithLongRunsOfSpaces(): iterable
    {
        $spaces = str_repeat(' ', 20000);

        yield 'mapping key' => [['a'.$spaces.'b' => 'c'], 'a'.$spaces.'b: c'];
        yield 'mapping key followed by a tab' => [['a' => 'c'], 'a'.$spaces."\t: c"];
        yield 'mapping key in a sequence' => [[['a'.$spaces.'b' => 'c']], '- a'.$spaces.'b: c'];
        yield 'mapping value in a sequence' => [[['a' => 'b'.$spaces.'c']], '- a: b'.$spaces.'c'];
        yield 'tagged scalar' => ['x', '!!str'.$spaces.'x'];
        yield 'tagged mapping value' => [['a' => 'x'], 'a: !!str'.$spaces.'x'];
    }

    public function testParseAnchorsNamedZero()
    {
        $this->assertSame(['a', 'a'], $this->parser->parse("- &0 a\n- *0"));
        $this->assertSame(['k' => 'a', 'l' => 'a'], $this->parser->parse("k: &0 a\nl: *0"));
    }

    public function testParseNestedBlocksWithManyEmptyLines()
    {
        $yaml = '';
        for ($i = 0; $i < 100; ++$i) {
            $yaml .= str_repeat(' ', $i)."k:\n";
        }
        $yaml .= str_repeat(' ', 100)."a: 1\n".str_repeat("\n#", 10000)."\n";
        $yaml .= str_repeat(' ', 100).'b: !php/object '.serialize(new MemoryUsageRecorder());

        $memoryUsage = memory_get_usage();
        $data = $this->parser->parse($yaml, Yaml::PARSE_OBJECT);

        for ($i = 0; $i < 100; ++$i) {
            $data = $data['k'];
        }

        $this->assertSame(1, $data['a']);
        $this->assertInstanceOf(MemoryUsageRecorder::class, $data['b']);

        // the empty and comment lines used to be copied by each nesting level
        $this->assertLessThan(10 * 1024 * 1024, MemoryUsageRecorder::$memoryUsage - $memoryUsage);
    }

    public function testParseNestedSequencesOnOneLineWithManyCommentLines()
    {
        $yaml = str_repeat('- ', 100).'!php/object '.serialize(new MemoryUsageRecorder()).str_repeat("\n#", 10000);

        $memoryUsage = memory_get_usage();
        $data = $this->parser->parse($yaml, Yaml::PARSE_OBJECT);

        for ($i = 0; $i < 100; ++$i) {
            $data = $data[0];
        }

        $this->assertInstanceOf(MemoryUsageRecorder::class, $data);

        // the comment lines that start a nested block used to be copied by each nesting level
        $this->assertLessThan(10 * 1024 * 1024, MemoryUsageRecorder::$memoryUsage - $memoryUsage);
    }

    public function testParseNestedBlocksWithHigherMaxNestingLevel()
    {
        $yaml = str_repeat('- ', 255).'!php/object '.serialize(new MemoryUsageRecorder()).str_repeat("\n#".str_repeat('-', 200), 1000);

        $memoryUsage = memory_get_usage();
        $data = (new Parser(256))->parse($yaml, Yaml::PARSE_OBJECT);

        for ($i = 0; $i < 255; ++$i) {
            $data = $data[0];
        }

        $this->assertInstanceOf(MemoryUsageRecorder::class, $data);

        // with a higher limit, the lines of smaller documents used to be copied by each nesting level
        $this->assertLessThan(20 * 1024 * 1024, MemoryUsageRecorder::$memoryUsage - $memoryUsage);
    }

    #[DataProvider('provideNestedBlocksWithManyBytes')]
    public function testParseNestedBlocksWithManyBytes(int $lines, int $length)
    {
        $yaml = '';
        for ($i = 0; $i < 100; ++$i) {
            $yaml .= str_repeat(' ', $i)."k:\n";
        }
        for ($i = 0; $i < $lines; ++$i) {
            $yaml .= str_repeat(' ', 100)."a$i: ".str_repeat('x', $length)."\n";
        }
        $yaml .= str_repeat(' ', 100).'b: !php/object '.serialize(new MemoryUsageRecorder());

        $memoryUsage = memory_get_usage();
        $data = $this->parser->parse($yaml, Yaml::PARSE_OBJECT);

        for ($i = 0; $i < 100; ++$i) {
            $data = $data['k'];
        }

        $this->assertSame(str_repeat('x', $length), $data['a'.($lines - 1)]);
        $this->assertInstanceOf(MemoryUsageRecorder::class, $data['b']);

        // the lines used to be copied by each nesting level
        $this->assertLessThan(10 * 1024 * 1024, MemoryUsageRecorder::$memoryUsage - $memoryUsage);
    }

    public static function provideNestedBlocksWithManyBytes(): iterable
    {
        yield 'many lines' => [10000, 1];
        yield 'long lines' => [2, 500000];
    }

    public function testParseNestedSequencesOnOneLineWithManyLines()
    {
        $yaml = str_repeat('- ', 100)."a0: 0\n";
        for ($i = 1; $i < 10000; ++$i) {
            $yaml .= str_repeat(' ', 200)."a$i: $i\n";
        }
        $yaml .= str_repeat(' ', 200).'b: !php/object '.serialize(new MemoryUsageRecorder());

        $memoryUsage = memory_get_usage();
        $data = $this->parser->parse($yaml, Yaml::PARSE_OBJECT);

        for ($i = 0; $i < 100; ++$i) {
            $data = $data[0];
        }

        $this->assertSame(9999, $data['a9999']);
        $this->assertInstanceOf(MemoryUsageRecorder::class, $data['b']);

        // the lines used to be copied by each nesting level
        $this->assertLessThan(10 * 1024 * 1024, MemoryUsageRecorder::$memoryUsage - $memoryUsage);
    }

    public function testParseDeeplyNestedCompactSequenceAndMappings()
    {
        $yaml = "root:\n";
        for ($i = 0; $i < 60; ++$i) {
            $indent = str_repeat('  ', $i + 1);
            $yaml .= $indent."-\n".$indent."  level: $i\n".$indent."  child:\n";
        }
        $leafIndent = str_repeat('  ', 62);
        for ($i = 0; $i < 1000; ++$i) {
            $yaml .= $leafIndent."item_$i: value_$i\n";
        }

        $data = (new Parser(128))->parse($yaml);
        $cursor = $data['root'];
        for ($i = 0; $i < 60; ++$i) {
            $this->assertSame($i, $cursor[0]['level']);
            $cursor = $cursor[0]['child'];
        }

        $this->assertSame('value_999', $cursor['item_999']);
    }

    public function testCommentAtAncestorIndentationDoesNotLeakIntoNestedBlockScalar()
    {
        $yaml = <<<'YAML'
            root:
              - nested:
                  - item:
                      scalar: |
                          line1
                          line2
                # comment at ancestor indent
                      next_key: ok
            YAML;

        $this->assertSame([
            'root' => [
                [
                    'nested' => [
                        [
                            'item' => [
                                'scalar' => "line1\nline2\n",
                                'next_key' => 'ok',
                            ],
                        ],
                    ],
                ],
            ],
        ], $this->parser->parse($yaml));
    }

    public function testDedentToIntermediateAncestorAndTrailingSiblings()
    {
        $yaml = <<<'YAML'
            a:
              b:
                - k1: 1
                  k2:
                    c: 2
                - k1: 3
              sibling: 4
            YAML;

        $this->assertSame([
            'a' => [
                'b' => [
                    ['k1' => 1, 'k2' => ['c' => 2]],
                    ['k1' => 3],
                ],
                'sibling' => 4,
            ],
        ], $this->parser->parse($yaml));
    }

    public function testInvalidIntermediateDedentThrowsIndentationProblem()
    {
        $yaml = <<<'YAML'
            a:
                b:
                    c: 1
                  bad: 2
            YAML;

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Indentation problem at line 4 (near "  bad: 2").');

        $this->parser->parse($yaml);
    }

    public function testParseHandlesTrailingNewlinesAfterDocumentEndMarker()
    {
        $yaml = "---\nfoo: bar\n...\n\n";

        $this->assertSame(['foo' => 'bar'], $this->parser->parse($yaml));
    }

    public function testDocumentEndMarkerIsAWholeLine()
    {
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("foo: bar\n...\n"));
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("foo: bar\n... # comment\n# comment\n"));
        $this->assertSame(['foo' => 'wait...'], $this->parser->parse("---\nfoo: wait..."));
        $this->assertSame(['foo' => "a\n...\n"], $this->parser->parse("---\nfoo: |\n  a\n  ...\n"));
    }

    public function testIndentedDocumentMarkersAreContent()
    {
        $this->assertSame(['foo' => '---'], $this->parser->parse("foo:\n  ---\n"));
        $this->assertSame(['foo' => 'a ...'], $this->parser->parse("foo:\n  a\n  ...\n"));
    }

    public function testDocumentEndMarkerFollowedByAnotherDocument()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Multiple documents are not supported at line 2 (near "...").');

        $this->parser->parse("foo\n...\nbar");
    }

    public function testContentOnTheDocumentStartMarkerLine()
    {
        $this->assertSame('foo', $this->parser->parse('--- foo'));
        $this->assertSame(['a', 'b'], $this->parser->parse("--- [a, b]\n"));
        $this->assertSame('foo bar', $this->parser->parse("--- foo\nbar\n"));
        $this->assertSame('---foo', $this->parser->parse("---foo\n"));
        $this->assertNull($this->parser->parse('---'));
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("--- !custom &a\nfoo: bar\n"));
        $this->assertSame('a b', $this->parser->parse("--- >-\n  a\n  b\n"));
    }

    public function testDuplicateYamlDirective()
    {
        $this->expectException(ParseException::class);

        $this->parser->parse("%YAML 1.2\n%YAML 1.2\n---\nfoo\n");
    }

    public function testBlockMappingOnTheDocumentStartMarkerLine()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('A block collection cannot start on the line of the document start marker (---) at line 1 (near "foo: bar").');

        $this->parser->parse("--- foo: bar\n");
    }

    public function testBlockSequenceOnTheDocumentStartMarkerLine()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('A block collection cannot start on the line of the document start marker (---) at line 2 (near "- a").');

        $this->parser->parse("# comment\n--- - a\n- b\n");
    }

    public function testAnchorOnTheRootNode()
    {
        $this->assertSame('foo', $this->parser->parse('&a foo'));
        $this->assertSame('foo', $this->parser->parse('--- &a foo'));
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("&a\nfoo: bar\n"));
        $this->assertSameData(new TaggedValue('custom', 'x'), $this->parser->parse('!custom &a x', Yaml::PARSE_CUSTOM_TAGS));
    }

    #[DataProvider('provideIndentedDocuments')]
    public function testIndentedDocument(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideIndentedDocuments(): iterable
    {
        yield 'mapping' => [['a' => 1, 'b' => ['c' => 2]], "  a: 1\n  b:\n    c: 2\n"];
        yield 'sequence' => [[1, 2], "  - 1\n  - 2\n"];
        yield 'mapping after an empty line' => [['a' => 1, 'b' => 2], "\n  a: 1\n  b: 2\n"];
        yield 'sequence after an empty line' => [[1, 2], "\n  - 1\n  - 2\n"];
        yield 'mapping after the document start marker' => [['a' => 1, 'b' => 2], "---\n  a: 1\n  b: 2\n...\n"];
        yield 'sequence after the document start marker' => [[1, 2], "---\n  - 1\n  - 2\n"];
        yield 'less indented comments' => [['a' => 1, 'b' => 2], "# comment\n  a: 1\n# comment\n\n  b: 2\n # comment\n"];
        yield 'mapping after an anchor' => [['a' => 1, 'b' => 2], "&a\n  a: 1\n  b: 2\n"];
        yield 'block scalar' => [['a' => "foo\n  bar\n", 'b' => 1], "  a: |\n    foo\n      bar\n  b: 1\n"];
    }

    #[DataProvider('provideInvalidIndentedDocuments')]
    public function testInvalidIndentedDocument(string $message, string $yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        $this->parser->parse($yaml);
    }

    public static function provideInvalidIndentedDocuments(): iterable
    {
        yield 'unindented key' => ['Unable to parse at line 3 (near "b: 2").', "\n  a: 1\nb: 2\n"];
        yield 'less indented key' => ['Indentation problem at line 2 (near " b: 2").', "  a: 1\n b: 2\n"];
        yield 'less indented item' => ['Indentation problem at line 3 (near " - 2").', "---\n  - 1\n - 2\n"];
        yield 'error in a nested block' => ['The reserved indicator "@" cannot start a plain scalar; you need to quote the scalar at line 4 (near "c: @d").', "\n  a:\n    b: 1\n    c: @d\n"];
    }

    #[DataProvider('provideAnchorsOnTheFirstLineOfANestedBlock')]
    public function testAnchorOnTheFirstLineOfANestedBlock(mixed $expected, string $value)
    {
        $expected = ['k' => $expected, 'items' => [$expected, $expected]];

        $this->assertSameData($expected, $this->parser->parse("k:\n  $value\nitems:\n  - *a\n  -\n    *a\n", Yaml::PARSE_CUSTOM_TAGS));

        // a long run of comment lines makes the parser read the block in place
        $this->assertSameData($expected, $this->parser->parse("k:\n  $value".str_repeat("\n  # comment", 2000)."\nitems:\n  - *a\n  - *a\n", Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function provideAnchorsOnTheFirstLineOfANestedBlock(): iterable
    {
        yield 'scalar' => ['foo', '&a foo'];
        yield 'scalar with a comment' => ['foo', '&a foo # bar'];
        yield 'scalar with a colon' => ['http://example.com', '&a http://example.com'];
        yield 'quoted scalar' => ['foo: bar', '&a "foo: bar"'];
        yield 'multi-line quoted scalar' => ['foo bar', "&a 'foo\n  bar'"];
        yield 'flow sequence' => [[1, 2], '&a [1, 2]'];
        yield 'multi-line flow mapping' => [['x' => 1, 'y' => 2], "&a {x: 1,\n    y: 2}"];
        yield 'built-in tag' => ['12', '&a !!str 12'];
        yield 'custom tag after the anchor' => [new TaggedValue('custom', 'foo'), '&a !custom foo'];
        yield 'custom tag before the anchor' => [new TaggedValue('custom', 'foo'), '!custom &a foo'];
        yield 'custom tag of a mapping' => [new TaggedValue('custom', ['x' => 1]), "!custom &a\n  x: 1"];
        yield 'scalar on the next line' => ['foo', "&a\n  foo"];
        yield 'mapping on the next line' => [['x' => 1, 'y' => ['z' => 2]], "&a\n  x: 1\n  y:\n    z: 2"];
        yield 'sequence on the next line' => [[1, 2], "&a\n  - 1\n  - 2"];
        yield 'comments' => [['x' => 1], "# comment\n\n  &a # comment\n\n  # comment\n  x: 1"];
        yield 'nested anchor' => [['x' => 'foo', 'y' => 'foo'], "&a\n  x:\n    &b foo\n  y: *b"];
        yield 'mapping that is more indented' => [['x' => 1, 'y' => ['z' => 2]], "&a\n    x: 1\n    y:\n      z: 2"];
        yield 'sequence that is more indented' => [[1, 2], "&a # comment\n\n      - 1\n      - 2"];
        yield 'flow mapping that is more indented' => [['x' => 1], "&a\n    {x: 1}"];
        yield 'scalar with a less indented second line' => ['foo bar', "&a\n    foo\n  bar"];
        yield 'quoted scalar with a less indented second line' => ['foo: bar', "&a\n    \"foo:\n  bar\""];
        yield 'flow sequence with a less indented last line' => [[['x' => [1]]], "&a\n    [\n      {x: [1]}\n  ]"];
        yield 'multi-line flow mapping with a nested sequence' => [['x' => [1], 'y' => 2, 'z' => 3], "&a {x: [1], y: 2,\n    z: 3}"];
        yield 'line with only a tab' => [['x' => 1], "&a\n  \t\n  x: 1"];
        yield 'escaped space at the end of a line' => ['foo  bar', "&a \"foo\\ \n  bar\""];
        yield 'no value' => [null, '&a'];
    }

    public function testKeyThatStartsWithAnAmpersandInANestedBlock()
    {
        $this->assertSame(['k' => ['&:hover' => 'x', '&:focus' => ['y' => 1]]], $this->parser->parse("k:\n  &:hover: x\n  &:focus:\n    y: 1\n"));
        $this->assertSame(['k' => ['&:hover' => ['y' => 1]]], $this->parser->parse("k:\n  &:hover:\n    y: 1\n"));
        $this->assertSame(['k' => ['&a' => 'foo']], $this->parser->parse("k:\n  &a : foo\n"));
        $this->assertSame(['k' => ['&a foo' => 'bar']], $this->parser->parse("k:\n  &a foo: bar\n"));
        $this->assertSame(['k' => ['&a :foo' => 'bar']], $this->parser->parse("k:\n  &a :foo: bar\n"));
        $this->assertSame(['k' => ['&:hover [disabled]' => 'x']], $this->parser->parse("k:\n  &:hover [disabled]: x\n"));
        $this->assertSame(['k' => ['&a "x" y' => 1]], $this->parser->parse("k:\n  &a \"x\" y: 1\n"));
        $this->assertSame(['k' => ['&a - x' => 1]], $this->parser->parse("k:\n  <<:\n    &a - x: 1\n"));
    }

    public function testLessIndentedLineAfterTheContentOfAnAnchoredBlock()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unable to parse at line 4 (near "y: 2").');

        $this->parser->parse("k:\n  &a\n    x: 1\n  y: 2\n");
    }

    public function testAnchorOnTheFirstLineOfANestedBlockInASequence()
    {
        $this->assertSame(['foo', ['x' => 1], 'foo', ['x' => 1]], $this->parser->parse("-\n  &a foo\n-\n  &b\n  x: 1\n- *a\n- *b\n"));
    }

    public function testAnchorOnTheFirstLineOfAMergedBlock()
    {
        $expected = ['foo' => ['x' => 1, 'y' => 2], 'bar' => 3];

        $this->assertSame($expected, $this->parser->parse("foo:\n  <<:\n    &a\n    x: 1\n    y: 2\nbar: 3\n"));
        $this->assertSame($expected, $this->parser->parse("foo:\n  <<:\n    &a\n    - x: 1\n    - y: 2\nbar: 3\n"));
        $this->assertSame($expected, $this->parser->parse("foo:\n  <<:\n    &a # comment\n    - x: 1\n    - y: 2\n".str_repeat("    # comment\n", 2000)."bar: 3\n"));
        $this->assertSame($expected, $this->parser->parse("foo:\n  <<:\n    &a [{x: 1}, {y: 2}]\nbar: 3\n"));
    }

    public function testCircularReferenceToTheAnchorOfANestedBlock()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Circular reference [a, a] detected for reference "a" at line 3 (near "x: *a").');

        $this->parser->parse("k:\n  &a\n  x: *a\n");
    }

    public function testErrorLineAfterTheAnchorOfANestedBlock()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Reference "b" does not exist at line 5 (near "y: *b").');

        $this->parser->parse("k:\n  &a\n  # comment\n  x: 1\n  y: *b\n");
    }

    public function testEmptyLinesBeforeTheDocumentStartMarker()
    {
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("# license\n\n---\nfoo: bar\n"));
        $this->assertSame(['foo' => 'bar'], $this->parser->parse("%YAML 1.2\n\n---\nfoo: bar\n"));
    }

    public function testParseDistinguishesHashesInInlineValuesFromComments()
    {
        $this->assertSame(
            ['items' => ['part#2', 'next##3', 'last']],
            $this->parser->parse("items: [part#2 # comment\n  , next##3\t# comment\n  , last]"),
        );
    }

    public function testParseInlineMappingWithAnchoredQuotedValueContainingBraces()
    {
        $this->assertSame(
            ['foo' => '${FOO}', 'bar' => '${FOO}'],
            $this->parser->parse('{ foo: &a "${FOO}", bar: *a }'),
        );
    }

    public function testParseInlineMappingWithAnchoredQuotedValue()
    {
        $this->assertSame(
            ['foo' => 'FOO', 'bar' => 'FOO'],
            $this->parser->parse('{ foo: &a "FOO", bar: *a }'),
        );
    }

    public function testParseInlineMappingWithAnchoredKey()
    {
        $this->assertSame(['map' => ['foo' => 'bar'], 'alias' => 'foo'], $this->parser->parse("map: { &a foo: bar }\nalias: *a\n"));
    }

    public function testParseAliasAsMappingKey()
    {
        $yaml = <<<YAML
            foo: &a bar
            *a : baz
            map: { *a : qux }
            YAML;

        $this->assertSame(['foo' => 'bar', 'bar' => 'baz', 'map' => ['bar' => 'qux']], $this->parser->parse($yaml));
    }

    #[DataProvider('provideUnindentedSequencesAfterBlankLines')]
    public function testParseUnindentedSequenceAfterBlankLines(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideUnindentedSequencesAfterBlankLines(): iterable
    {
        $expected = ['collections' => ['pages'], 'title' => 'Main'];

        yield 'blank line' => [$expected, "collections:\n\n- pages\ntitle: Main"];
        yield 'comment and blank line' => [$expected, "collections:\n# comment\n\n- pages\ntitle: Main"];
        yield 'blank line and comment' => [$expected, "collections:\n\n# comment\n- pages\ntitle: Main"];
        yield 'many blank lines' => [$expected, "collections:\n".str_repeat("\n", 2000)."- pages\ntitle: Main"];
        yield 'nested' => [['a' => ['b' => ['x'], 'c' => 1]], "a:\n  b:\n\n  - x\n  c: 1"];
        yield 'empty item' => [['d' => [null], 'k' => null], "d:\n\n-\n\nk:"];
    }

    #[DataProvider('provideLessIndentedCommentsAfterBlockScalars')]
    public function testParseLessIndentedCommentAfterBlockScalar(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideLessIndentedCommentsAfterBlockScalars(): iterable
    {
        yield 'empty literal' => [['a' => ['text' => '', 'b' => 'c']], "a:\n  text: |\n # comment\n  b: c"];
        yield 'empty literal in a sequence' => [[['k' => '']], "- k: |\n #"];
        yield 'empty literal item' => [['a' => ['', 'd']], "a:\n  - |\n # comment\n  - d"];
        yield 'indentation indicator' => [['a' => ['b' => " x\n"]], "a:\n    b: |1\n      x\n   # comment"];
        yield 'folded with indentation indicator' => [['a' => ['k' => " a\n b"]], "a:\n  k: >1-\n    a\n    b\n #c"];
        yield 'long block' => [['a' => ['text' => '', 'b' => str_repeat('x', 10000)]], "a:\n  text: |\n # comment\n  b: ".str_repeat('x', 10000)];
        yield 'many blank lines' => [['a' => ['text' => '', 'b' => 'c']], "a:\n  text: |\n # comment\n".str_repeat("\n", 2000).'  b: c'];
    }

    #[DataProvider('provideLinesOfSpacesAndTabsAfterSequenceItems')]
    public function testParseLineOfSpacesAndTabsAfterSequenceItem(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideLinesOfSpacesAndTabsAfterSequenceItems(): iterable
    {
        yield 'mapping item' => [[['x' => 'y']], "- x: y\n \t"];
        yield 'quoted item' => [['on'], "- 'on'\n \t "];
        yield 'before another item' => [[['x' => 'y'], 'z'], "- x: y\n \t\n- z"];
    }

    #[DataProvider('provideErrorsAfterTheFirstLine')]
    public function testParseErrorReportsItsLine(string $yaml, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        $this->parser->parse($yaml);
    }

    public static function provideErrorsAfterTheFirstLine(): iterable
    {
        yield 'duplicate key' => ["k:\nk:\n ''", 'Duplicate key "k" detected at line 2 (near "k:").'];
        yield 'mapping item after a sequence and a document start' => ["---\n- x\na:", 'You cannot define a mapping item when in a sequence at line 3 (near "a:").'];
        yield 'mapping item after a nested sequence' => ["-\n - c\n k:", 'You cannot define a mapping item when in a sequence at line 3 (near "k:").'];
        yield 'missing reference in a nested mapping' => ["x: 1\ns:\n d: *foo", 'Reference "foo" does not exist at line 3 (near "d: *foo").'];
        yield 'missing empty reference in a nested mapping' => ["s:\n d: *", 'Reference "" does not exist at line 2 (near "d: *").'];
        yield 'missing reference in a nested sequence' => ["x: 1\ns:\n - *foo", 'Reference "foo" does not exist at line 3 (near "- *foo").'];
        yield 'circular reference' => ["x: 1\na: &a\n  b: *a", 'Circular reference [a, a] detected for reference "a" at line 3 (near "b: *a").'];
        yield 'circular reference in a merge key' => ["x: 1\na: &a\n  <<: *a", 'Circular reference [a, a] detected for reference "a" at line 3 (near "<<: *a").'];
        yield 'merge key without value' => ["x: 1\n<<:\n\n", 'YAML merge keys used with a scalar value instead of an array at line 2 (near "<<:").'];
        yield 'anchored merge key with a scalar block' => ["x: 1\n<<: &a\n  foo", 'YAML merge keys used with a scalar value instead of an array at line 2 (near "<<: &a").'];
    }

    #[DataProvider('provideMergeKeysWithMultiLineFlowCollections')]
    public function testParseMergeKeyWithMultiLineFlowCollection(array $expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideMergeKeysWithMultiLineFlowCollections(): iterable
    {
        yield 'mapping' => [['x' => ['a' => 1, 'z' => 2]], "x:\n  <<: {a: 1,\n    z: 2}"];
        yield 'mapping followed by a comment and a key' => [['a' => 1, 'z' => 2, 'b' => 3], "<<: {a: 1,\n  z: 2} # comment\nb: 3"];
        yield 'sequence' => [['a' => ['p' => 1], 'b' => ['q' => 2], 'c' => ['p' => 1, 'q' => 2, 'r' => 3]], "a: &a {p: 1}\nb: &b {q: 2}\nc:\n  <<: [*a,\n    *b]\n  r: 3"];
    }

    #[DataProvider('provideUnindentedValuesAfterBlankLines')]
    public function testParseUnindentedValueAfterBlankLineThrows(string $yaml, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        $this->parser->parse($yaml);
    }

    public static function provideUnindentedValuesAfterBlankLines(): iterable
    {
        yield 'sequence item' => ["-\n\nfoo", 'Indentation problem at line 3 (near "foo").'];
        yield 'sequence item and comment' => ["-\n# comment\nfoo", 'Indentation problem at line 3 (near "foo").'];
        yield 'sequence item with a comment' => ["- # comment\n\nfoo", 'Indentation problem at line 3 (near "foo").'];
        yield 'nested sequence item' => ["a:\n  -\n\n  foo", 'Indentation problem at line 4 (near "foo").'];
        yield 'many blank lines' => ["a:\n  -\n".str_repeat("\n", 2000).'  foo', 'Indentation problem at line 2003 (near "foo").'];
        yield 'merge key' => ["<<:\n\nd: 1", 'Indentation problem at line 3 (near "d: 1").'];
        yield 'nested merge key' => ["x:\n  <<:\n  # comment\n  d: 1", 'Indentation problem at line 4 (near "d: 1").'];
    }

    #[DataProvider('provideIndentedValuesAfterBlankLines')]
    public function testParseIndentedValueAfterBlankLine($expected, string $yaml)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function provideIndentedValuesAfterBlankLines(): iterable
    {
        yield 'sequence item' => [['foo'], "-\n\n  foo"];
        yield 'sequence item and comment' => [['foo'], "- \n# comment\n  foo"];
        yield 'next sequence item' => [[null, 'foo'], "-\n\n- foo"];
        yield 'nested sequence item' => [['a' => ['foo']], "a:\n  -\n\n    foo"];
        yield 'mapping' => [['a' => ['b' => 1]], "a:\n\n  b: 1"];
        yield 'merge key' => [['d' => 1], "<<:\n\n  d: 1"];
    }

    #[DataProvider('getUnterminatedFlowCollectionBeforeDedent')]
    public function testUnterminatedFlowCollectionBeforeDedentThrows(string $yaml, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        $this->parser->parse($yaml);
    }

    public static function getUnterminatedFlowCollectionBeforeDedent(): array
    {
        return [
            'sequence in mapping' => [
                "a:\n  b: 1\n  c: [x,\n   \nd: 2",
                'Malformed inline YAML string at line 4 (near " ").',
            ],
            'sequence as mapping value block' => [
                "m:\n [\n  \nt",
                'Malformed inline YAML string at line 3 (near " ").',
            ],
            'sequence in sequence' => [
                "-\n [\n -\n-",
                'Malformed inline YAML string at line 3 (near "-").',
            ],
            'mapping in sequence' => [
                "-\n {\n-",
                'Malformed inline YAML string at line 2 (near "{").',
            ],
        ];
    }

    #[DataProvider('getWhitespaceOnlyLineContainingTab')]
    public function testWhitespaceOnlyLineContainingTabIsIgnored(string $yaml, mixed $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function getWhitespaceOnlyLineContainingTab(): array
    {
        return [
            'after a key without value' => ["a:\n  \t\n", ['a' => null]],
            'after a key without value, spaces after the tab' => ["a:\n   \t  \n", ['a' => null]],
            'after a top-level scalar' => ["x\n \t", 'x'],
            'after an empty nested sequence item' => ["- -\n \t\n- x", [[null], 'x']],
            'after empty nested sequence items' => ["- - -\n   \t\n  -\n- x", [[[null], null], 'x']],
        ];
    }

    #[DataProvider('getPlainScalarsAfterATagLine')]
    public function testPlainScalarAfterATagLineThrows(string $yaml, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        $this->parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
    }

    public static function getPlainScalarsAfterATagLine(): array
    {
        return [
            'top-level' => ["!foo\nbar", 'Unable to parse at line 2 (near "bar").'],
            'nested' => ["a:\n  !foo\n  bar", 'Unable to parse at line 3 (near "bar").'],
            'tagged scalar' => ["!foo\n!bar x", 'Unable to parse at line 2 (near "!bar x").'],
            'tag line and sequence' => ["!foo\n!foo\n- 1", 'Unable to parse at line 2 (near "!foo").'],
        ];
    }

    #[DataProvider('getUnindentedSequenceEndingWithEmptyItem')]
    public function testUnindentedSequenceEndingWithEmptyItemBeforeSiblingKey(string $yaml, array $expected)
    {
        $this->assertSame($expected, $this->parser->parse($yaml));
    }

    public static function getUnindentedSequenceEndingWithEmptyItem(): array
    {
        return [
            'empty item' => ["c:\n-\nx: 1", ['c' => [null], 'x' => 1]],
            'empty item after another item' => ["c:\n- a\n-\nx: 1", ['c' => ['a', null], 'x' => 1]],
            'empty item followed by a blank line' => ["c:\n-\n\nx: 1", ['c' => [null], 'x' => 1]],
            'empty item with a comment' => ["c:\n- # comment\nx: 1", ['c' => [null], 'x' => 1]],
            'empty item with an anchor' => ["c:\n- &a\nx: 1", ['c' => [null], 'x' => 1]],
            'nested' => ["a:\n  c:\n  - b\n  -\n  x: 1\ny: 2", ['a' => ['c' => ['b', null], 'x' => 1], 'y' => 2]],
        ];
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

class MemoryUsageRecorder
{
    public static int $memoryUsage;

    public function __unserialize(array $data): void
    {
        self::$memoryUsage = memory_get_usage();
    }
}

class B
{
    public $b = 'foo';

    public const FOO = 'foo';
    public const BAR = 'bar';
    public const BAZ = 'baz';
    public const TRUE_STRING = 'true';
    public const ALIAS_STRING = '*foo';
    public const MERGE_KEY = '<<';
}
