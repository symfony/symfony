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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\BadMethodCallException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\Tests\Fixtures\Dummy;
use Symfony\Component\Serializer\Tests\Fixtures\EnvelopedMessage;
use Symfony\Component\Serializer\Tests\Fixtures\EnvelopedMessageNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\EnvelopeNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\EnvelopeObject;
use Symfony\Component\Serializer\Tests\Fixtures\NormalizableTraversableDummy;
use Symfony\Component\Serializer\Tests\Fixtures\ScalarDummy;
use Symfony\Component\Serializer\Tests\Fixtures\ScalarTraversableDummy;

class XmlEncoderTest extends TestCase
{
    private XmlEncoder $encoder;
    private string $exampleDateTimeString = '2017-02-19T15:16:08+0300';

    protected function setUp(): void
    {
        $this->encoder = new XmlEncoder();
        $serializer = new Serializer([new CustomNormalizer()], ['xml' => new XmlEncoder()]);
        $this->encoder->setSerializer($serializer);
    }

    #[DataProvider('validEncodeProvider')]
    public function testEncode(string $expected, mixed $data, array $context = [])
    {
        $this->assertSame($expected, $this->encoder->encode($data, 'xml', $context));
    }

    /**
     * @return iterable<array{0: string, 1: mixed, 2?: array}>
     */
    public static function validEncodeProvider(): iterable
    {
        $obj = new ScalarDummy();
        $obj->xmlFoo = 'foo';

        yield 'encode scalar' => [
            '<?xml version="1.0"?>'."\n"
            .'<response>foo</response>'."\n",
            $obj,
        ];

        yield 'encode array object' => [
            '<?xml version="1.0"?>'."\n"
            .'<response><foo>bar</foo></response>'."\n",
            new \ArrayObject(['foo' => 'bar']),
        ];

        yield 'encode empty array object' => [
            '<?xml version="1.0"?>'."\n".'<response/>'."\n",
            new \ArrayObject(),
        ];

        $obj = new ScalarDummy();
        $obj->xmlFoo = [
            'foo-bar' => [
                '@id' => 1,
                '@name' => 'Bar',
            ],
            'Foo' => [
                'Bar' => 'Test',
                '@Type' => 'test',
            ],
            'föo_bär' => 'a',
            'Bar' => [1, 2, 3],
            'a' => 'b',
            'scalars' => [
                '@bool-true' => true,
                '@bool-false' => false,
                '@int' => 3,
                '@float' => 3.4,
                '@string' => 'a',
            ],
        ];

        yield 'attributes' => [
            '<?xml version="1.0"?>'."\n".
            '<response>'.
            '<foo-bar id="1" name="Bar"/>'.
            '<Foo Type="test"><Bar>Test</Bar></Foo>'.
            '<föo_bär>a</föo_bär>'.
            '<Bar>1</Bar>'.
            '<Bar>2</Bar>'.
            '<Bar>3</Bar>'.
            '<a>b</a>'.
            '<scalars bool-true="1" bool-false="0" int="3" float="3.4" string="a"/>'.
            '</response>'."\n",
            $obj,
        ];

        $obj = new ScalarDummy();
        $obj->xmlFoo = [
            'foo-bar' => 'a',
            'foo_bar' => 'a',
            'föo_bär' => 'a',
        ];

        yield 'element name valid' => [
            '<?xml version="1.0"?>'."\n".
            '<response>'.
            '<foo-bar>a</foo-bar>'.
            '<foo_bar>a</foo_bar>'.
            '<föo_bär>a</föo_bär>'.
            '</response>'."\n",
            $obj,
        ];

        $xml = simplexml_load_string('<firstname>Peter</firstname>');
        $array = ['person' => $xml];

        yield 'encode SimpleXML' => [
            '<?xml version="1.0"?>'."\n".
            '<response><person><firstname>Peter</firstname></person></response>'."\n",
            $array,
        ];

        $xml = simplexml_load_string('<firstname>Peter</firstname>');
        $array = ['person' => $xml];

        yield 'encode XML attributes' => [
            '<?xml version="1.1" encoding="utf-8" standalone="yes"?>'."\n".
            '<response><person><firstname>Peter</firstname></person></response>'."\n",
            $array,
            [
                'xml_version' => '1.1',
                'xml_encoding' => 'utf-8',
                'xml_standalone' => true,
            ],
        ];

        yield 'encode removing empty tags' => [
            '<?xml version="1.0"?>'."\n".
            '<response><person><firstname>Peter</firstname></person></response>'."\n",
            ['person' => ['firstname' => 'Peter', 'lastname' => null]],
            ['remove_empty_tags' => true],
        ];

        yield 'encode not removing empty tags' => [
            '<?xml version="1.0"?>'."\n".
            '<response><person><firstname>Peter</firstname><lastname/></person></response>'."\n",
            ['person' => ['firstname' => 'Peter', 'lastname' => null]],
        ];

        yield 'encode with context' => [
            <<<'XML'
                <?xml version="1.0"?>
                <response>
                  <person>
                    <name>George Abitbol</name>
                    <age></age>
                  </person>
                </response>

                XML,
            ['person' => ['name' => 'George Abitbol', 'age' => null]],
            [
                'xml_format_output' => true,
                'save_options' => \LIBXML_NOEMPTYTAG,
            ],
        ];

        yield 'encode scalar root attributes' => [
            '<?xml version="1.0"?>'."\n".
            '<response eye-color="brown">Paul</response>'."\n",
            [
                '#' => 'Paul',
                '@eye-color' => 'brown',
            ],
        ];

        yield 'encode root attributes' => [
            '<?xml version="1.0"?>'."\n".
            '<response eye-color="brown"><firstname>Paul</firstname></response>'."\n",
            [
                'firstname' => 'Paul',
                '@eye-color' => 'brown',
            ],
        ];

        yield 'encode with CDATA wrapping with default pattern #1' => [
            '<?xml version="1.0"?>'."\n".
            '<response><firstname><![CDATA[Paul & Martha <or Me>]]></firstname></response>'."\n",
            ['firstname' => 'Paul & Martha <or Me>'],
        ];

        yield 'encode with CDATA wrapping with default pattern #2' => [
            '<?xml version="1.0"?>'."\n".
            '<response><lastname>O\'Donnel</lastname></response>'."\n",
            ['lastname' => 'O\'Donnel'],
        ];

        yield 'encode with CDATA wrapping with default pattern #3' => [
            '<?xml version="1.0"?>'."\n".
            '<response><firstname><![CDATA[Paul & Martha]]></firstname></response>'."\n",
            ['firstname' => 'Paul & Martha'],
        ];

        yield 'encode with CDATA wrapping with custom pattern #1' => [
            '<?xml version="1.0"?>'."\n".
            '<response><firstname><![CDATA[Paul & Martha <or Me>]]></firstname></response>'."\n",
            ['firstname' => 'Paul & Martha <or Me>'],
            ['cdata_wrapping_pattern' => '/[<>&"\']/'],
        ];

        yield 'encode with CDATA wrapping with custom pattern #2' => [
            '<?xml version="1.0"?>'."\n".
            '<response><lastname><![CDATA[O\'Donnel]]></lastname></response>'."\n",
            ['lastname' => 'O\'Donnel'],
            ['cdata_wrapping_pattern' => '/[<>&"\']/'],
        ];

        yield 'encode with CDATA wrapping with custom pattern #3' => [
            '<?xml version="1.0"?>'."\n".
            '<response><firstname>Paul and Martha</firstname></response>'."\n",
            ['firstname' => 'Paul and Martha'],
            ['cdata_wrapping_pattern' => '/[<>&"\']/'],
        ];

        yield 'enable CDATA wrapping' => [
            '<?xml version="1.0"?>'."\n".
            '<response><firstname><![CDATA[Paul & Martha <or Me>]]></firstname></response>'."\n",
            ['firstname' => 'Paul & Martha <or Me>'],
            ['cdata_wrapping' => true],
        ];

        yield 'disable CDATA wrapping' => [
            '<?xml version="1.0"?>'."\n".
            '<response><firstname>Paul &amp; Martha &lt;or Me&gt;</firstname></response>'."\n",
            ['firstname' => 'Paul & Martha <or Me>'],
            ['cdata_wrapping' => false],
        ];

        yield 'encode scalar with attribute' => [
            '<?xml version="1.0"?>'."\n".
            '<response><person eye-color="brown">Peter</person></response>'."\n",
            ['person' => ['@eye-color' => 'brown', '#' => 'Peter']],
        ];

        yield 'encode' => [
            self::getXmlSource(),
            self::getObject(),
        ];

        yield 'encode with namespace' => [
            self::getNamespacedXmlSource(),
            self::getNamespacedArray(),
        ];
    }

    #[\PHPUnit\Framework\Attributes\TestWith([['reference' => "order\0suffix"]])]
    #[\PHPUnit\Framework\Attributes\TestWith([['reference' => "order&item\0suffix"]])]
    #[\PHPUnit\Framework\Attributes\TestWith([['@reference' => "order\0suffix"]])]
    public function testEncodeRejectsTruncatedXmlValues(array $data)
    {
        $this->expectException(NotEncodableValueException::class);

        $this->encoder->encode($data, 'xml');
    }

    public function testEncodeSerializerXmlRootNodeNameOption()
    {
        $options = ['xml_root_node_name' => 'test'];
        $this->encoder = new XmlEncoder();
        $serializer = new Serializer([], ['xml' => new XmlEncoder()]);
        $this->encoder->setSerializer($serializer);

        $array = [
            'person' => ['@eye-color' => 'brown', '#' => 'Peter'],
        ];

        $expected = '<?xml version="1.0"?>'."\n".
            '<test><person eye-color="brown">Peter</person></test>'."\n";

        $this->assertSame($expected, $serializer->serialize($array, 'xml', $options));
    }

    public function testEncodeTraversableWhenNormalizable()
    {
        $this->encoder = new XmlEncoder();
        $serializer = new Serializer([new CustomNormalizer()], ['xml' => new XmlEncoder()]);
        $this->encoder->setSerializer($serializer);

        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><foo>normalizedFoo</foo><bar>normalizedBar</bar></response>

            XML;

        $this->assertSame($expected, $serializer->serialize(new NormalizableTraversableDummy(), 'xml'));
    }

    public function testDocTypeIsNotAllowed()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Document types are not allowed.');
        $this->encoder->decode('<?xml version="1.0"?><!DOCTYPE foo><foo></foo>', 'foo');
    }

    public function testDecodeWithoutRootNode()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid XML data, it does not contain a root node.');
        $this->encoder->decode('<?xml version="1.0"?><foo></foo>', 'xml', [XmlEncoder::DECODER_IGNORED_NODE_TYPES => [\XML_ELEMENT_NODE]]);
    }

    public function testDecodeScalar()
    {
        $source = '<?xml version="1.0"?>'."\n".
            '<response>foo</response>'."\n";

        $this->assertSame('foo', $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeMixedAttributesWithAndWithoutTypeCasting()
    {
        $xml = '<product sku="0012" stock="0" price="0.50" currency="EUR"/>';

        $this->assertSame([
            '@sku' => '0012',
            '@stock' => 0,
            '@price' => 0.5,
            '@currency' => 'EUR',
            '#' => '',
        ], $this->encoder->decode($xml, 'xml'));
        $this->assertSame([
            '@sku' => '0012',
            '@stock' => '0',
            '@price' => '0.50',
            '@currency' => 'EUR',
            '#' => '',
        ], $this->encoder->decode($xml, 'xml', [XmlEncoder::TYPE_CAST_ATTRIBUTES => false]));
    }

    public function testDecodeBigDigitAttributes()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document index="182077241760011681341821060401202210011000045913000000017100">Name</document>
            XML;

        $this->assertSame(['@index' => 182077241760011681341821060401202210011000045913000000017100, '#' => 'Name'], $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeNegativeIntAttribute()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document index="-1234">Name</document>
            XML;

        $this->assertSame(['@index' => -1234, '#' => 'Name'], $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeFloatAttribute()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document index="12.11">Name</document>
            XML;

        $this->assertSame(['@index' => 12.11, '#' => 'Name'], $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeNegativeFloatAttribute()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document index="-12.11">Name</document>
            XML;

        $this->assertSame(['@index' => -12.11, '#' => 'Name'], $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeFloatAttributeWithZeroWholeNumber()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document index="0.123">Name</document>
            XML;

        $this->assertSame(['@index' => 0.123, '#' => 'Name'], $this->encoder->decode($source, 'xml'));
    }

    public function testNoTypeCastRootAttribute()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document a="123"></document>
            XML;

        $data = $this->encoder->decode($source, 'xml', ['xml_type_cast_attributes' => false]);
        $expected = [
            '@a' => '123',
            '#' => '',
        ];
        $this->assertSame($expected, $data);
    }

    public function testNoTypeCastAttribute()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document a="018" b="-12.11">
                <node a="018" b="-12.11"/>
            </document>
            XML;

        $data = $this->encoder->decode($source, 'xml', ['xml_type_cast_attributes' => false]);
        $expected = [
            '@a' => '018',
            '@b' => '-12.11',
            'node' => [
                '@a' => '018',
                '@b' => '-12.11',
                '#' => '',
            ],
        ];
        $this->assertSame($expected, $data);
    }

    public function testIntegerAttributesOutsideTheIntegerRangeCanStayStrings()
    {
        $data = $this->encoder->decode('<order id="9223372036854775809" offset="-9223372036854775809" quantity="42" scale="1e2"/>', 'xml', [XmlEncoder::BIGINT_AS_STRING => true]);

        $this->assertSame('9223372036854775809', $data['@id']);
        $this->assertSame('-9223372036854775809', $data['@offset']);
        $this->assertSame(42, $data['@quantity']);
        $this->assertSame(100.0, $data['@scale']);
    }

    public function testDoesNotTypeCastStringsStartingWith0()
    {
        $source = <<<XML
            <?xml version="1.0"?>
            <document a="018"></document>
            XML;

        $data = $this->encoder->decode($source, 'xml');
        $this->assertSame('018', $data['@a']);
    }

    public function testEncodeException()
    {
        if (\LIBXML_LOADED_VERSION >= 21300) {
            $this->markTestSkipped('libxml outputs a replacement character reference (&#xFFFD;) instead of failing.');
        }

        $this->expectException(NotEncodableValueException::class);
        $this->encoder->encode('Invalid character: '.\chr(7), 'xml');
    }

    public function testEncodeNestedTraversableWhenNormalizable()
    {
        $serializer = new Serializer([new CustomNormalizer()], ['xml' => new XmlEncoder()]);

        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><scalar>normalized</scalar><nested><foo>normalizedFoo</foo><bar>normalizedBar</bar></nested></response>

            XML;

        $data = ['scalar' => new ScalarTraversableDummy(), 'nested' => new NormalizableTraversableDummy()];

        $this->assertSame($expected, $serializer->serialize($data, 'xml'));
    }

    public function testDecode()
    {
        $source = $this->getXmlSource();
        $obj = $this->getObject();

        $this->assertEquals(get_object_vars($obj), $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeCdataWrapping()
    {
        $expected = [
            'firstname' => 'Paul <or Me>',
        ];

        $xml = '<?xml version="1.0"?>'."\n".
            '<response><firstname><![CDATA[Paul <or Me>]]></firstname></response>'."\n";

        $this->assertEquals($expected, $this->encoder->decode($xml, 'xml'));
    }

    public function testCdataSectionEndsAreKept()
    {
        $data = ['body' => 'if (a[b[0]]>1) {}', 'title' => ['@lang' => 'en', '#' => '<a>]]>]]>'], 'mixed' => ['#' => ']]>', 'b' => 'two']];

        $xml = $this->encoder->encode($data, 'xml');

        $this->assertSame('<?xml version="1.0"?>'."\n".'<response><body><![CDATA[if (a[b[0]]]]><![CDATA[>1) {}]]></body><title lang="en"><![CDATA[<a>]]]]><![CDATA[>]]]]><![CDATA[>]]></title><mixed><![CDATA[]]]]><![CDATA[>]]><b>two</b></mixed></response>'."\n", $xml);
        $this->assertSame(['body' => $data['body'], 'title' => $data['title'], 'mixed' => ['#cdata-section' => ']]>', 'b' => 'two']], $this->encoder->decode($xml, 'xml'));
        $this->assertSame(']]>', $this->encoder->decode($this->encoder->encode(']]>', 'xml'), 'xml'));
    }

    public function testDecodeAdjacentCdataSections()
    {
        $xml = '<root><a><![CDATA[one]]> <![CDATA[two]]></a><b><![CDATA[one]]><c/><![CDATA[two]]><![CDATA[three]]></b></root>';

        $this->assertSame([
            'a' => 'onetwo',
            'b' => ['#cdata-section' => ['one', 'twothree'], 'c' => ''],
        ], $this->encoder->decode($xml, 'xml'));
    }

    public function testCarriageReturnsAreKept()
    {
        $data = ['plain' => "Paul\r\nMartha", 'special' => "Paul &\r\n<Martha>\r"];

        $xml = $this->encoder->encode($data, 'xml');

        $this->assertSame('<?xml version="1.0"?>'."\n".'<response><plain>Paul&#13;'."\n".'Martha</plain><special>Paul &amp;&#13;'."\n".'&lt;Martha&gt;&#13;</special></response>'."\n", str_replace('&#xD;', '&#13;', $xml));
        $this->assertSame($data, $this->encoder->decode($xml, 'xml'));
    }

    public function testDecodeCdataWrappingAndWhitespace()
    {
        $expected = [
            'firstname' => 'Paul <or Me>',
        ];

        $xml = '<?xml version="1.0"?>'."\n".
            '<response><firstname>'."\n".
                '<![CDATA[Paul <or Me>]]></firstname></response>'."\n";

        $this->assertEquals($expected, $this->encoder->decode($xml, 'xml'));
    }

    public function testDecodeTextAndCdataWithElementSiblings()
    {
        $xml = '<root><title>one<b>two</b>three</title><body><![CDATA[one]]><b>two</b></body></root>';

        $this->assertSame([
            'title' => ['#text' => ['one', 'three'], 'b' => 'two'],
            'body' => ['#cdata-section' => 'one', 'b' => 'two'],
        ], $this->encoder->decode($xml, 'xml'));
    }

    public function testDecodeWithNamespace()
    {
        $source = $this->getNamespacedXmlSource();
        $array = $this->getNamespacedArray();

        $this->assertEquals($array, $this->encoder->decode($source, 'xml'));

        $source = '<?xml version="1.0"?>'."\n".
            '<response xmlns="http://www.w3.org/2005/Atom" xmlns:app="http://www.w3.org/2007/app" app:foo="bar">'.
            '</response>'."\n";

        $this->assertEquals([
            '@xmlns' => 'http://www.w3.org/2005/Atom',
            '@xmlns:app' => 'http://www.w3.org/2007/app',
            '@app:foo' => 'bar',
            '#' => '',
        ], $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeNamespacesOfRootNode()
    {
        $source = '<app:response xmlns:app="http://www.w3.org/2007/app" xmlns="" xmlns:media="http://example.com/?a=1&amp;b=2" xmlns:xml="http://www.w3.org/XML/1998/namespace" app:foo="bar">'.
            '<media:group xmlns:gd="http://schemas.google.com/g/2005"/>'.
            '</app:response>';

        $this->assertSame([
            '@app:foo' => 'bar',
            'media:group' => '',
            '@xmlns:media' => 'http://example.com/?a=1&b=2',
            '@xmlns' => null,
            '@xmlns:app' => 'http://www.w3.org/2007/app',
        ], $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeManyNamespacesOfRootNodeInLinearTime()
    {
        $source = '<response';
        for ($i = 0; $i < 25000; ++$i) {
            $source .= ' xmlns:n'.$i.'="urn:n"';
        }
        $source .= '><foo/></response>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($source);
        $parsingTime = microtime(true) - $start;

        $start = microtime(true);
        $data = $this->encoder->decode($source, 'xml');
        $decodingTime = microtime(true) - $start;

        $this->assertSame('urn:n', $data['@xmlns:n24999']);
        $this->assertLessThan(10 * $parsingTime + 0.1, $decodingTime);
    }

    public function testDecodeScalarWithAttribute()
    {
        $source = '<?xml version="1.0"?>'."\n".
            '<response><person eye-color="brown">Peter</person></response>'."\n";

        $expected = [
            'person' => ['@eye-color' => 'brown', '#' => 'Peter'],
        ];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeScalarRootAttributes()
    {
        $source = '<?xml version="1.0"?>'."\n".
            '<person eye-color="brown">Peter</person>'."\n";

        $expected = [
            '#' => 'Peter',
            '@eye-color' => 'brown',
        ];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeRootAttributes()
    {
        $source = '<?xml version="1.0"?>'."\n".
            '<person eye-color="brown"><firstname>Peter</firstname><lastname>Mac Calloway</lastname></person>'."\n";

        $expected = [
            'firstname' => 'Peter',
            'lastname' => 'Mac Calloway',
            '@eye-color' => 'brown',
        ];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeArray()
    {
        $source = '<?xml version="1.0"?>'."\n".
            '<response>'.
            '<people>'.
            '<person><firstname>Benjamin</firstname><lastname>Alexandre</lastname></person>'.
            '<person><firstname>Damien</firstname><lastname>Clay</lastname></person>'.
            '</people>'.
            '</response>'."\n";

        $expected = [
            'people' => ['person' => [
                ['firstname' => 'Benjamin', 'lastname' => 'Alexandre'],
                ['firstname' => 'Damien', 'lastname' => 'Clay'],
            ]],
        ];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeXMLWithProcessInstruction()
    {
        $source = <<<'XML'
            <?xml version="1.0"?>
            <?xml-stylesheet type="text/xsl" href="/xsl/xmlverbatimwrapper.xsl"?>
                <?display table-view?>
                <?sort alpha-ascending?>
                <response>
                    <foo>foo</foo>
                    <?textinfo whitespace is allowed ?>
                    <bar>a</bar>
                    <bar>b</bar>
                    <baz>
                        <key>val</key>
                        <key2>val</key2>
                        <item key="A B">bar</item>
                        <item>
                            <title>title1</title>
                        </item>
                        <?item ignore-title ?>
                        <item>
                            <title>title2</title>
                        </item>
                        <Barry>
                            <FooBar id="1">
                                <Baz>Ed</Baz>
                            </FooBar>
                        </Barry>
                    </baz>
                    <qux>1</qux>
                </response>
                <?instruction <value> ?>
            XML;
        $obj = $this->getObject();

        $this->assertEquals(get_object_vars($obj), $this->encoder->decode($source, 'xml'));
    }

    public function testCDataNamePattern()
    {
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><person><firstname><![CDATA[Benjamin]]></firstname><lastname><![CDATA[Alexandre]]></lastname><other>data</other></person><person><firstname><![CDATA[Damien]]></firstname><lastname><![CDATA[Clay]]></lastname><other>data</other></person></response>

            XML;
        $source = ['person' => [
            ['firstname' => 'Benjamin', 'lastname' => 'Alexandre', 'other' => 'data'],
            ['firstname' => 'Damien', 'lastname' => 'Clay', 'other' => 'data'],
        ]];

        $this->assertEquals($expected, $this->encoder->encode($source, 'xml', [
            XmlEncoder::CDATA_WRAPPING_NAME_PATTERN => '/(firstname|lastname)/',
        ]));
    }

    public function testDecodeIgnoreWhiteSpace()
    {
        $source = <<<'XML'
            <?xml version="1.0"?>
            <people>
                <person>
                    <firstname>Benjamin</firstname>
                    <lastname>Alexandre</lastname>
                </person>
                <person>
                    <firstname>Damien</firstname>
                    <lastname>Clay</lastname>
                </person>
            </people>
            XML;
        $expected = ['person' => [
            ['firstname' => 'Benjamin', 'lastname' => 'Alexandre'],
            ['firstname' => 'Damien', 'lastname' => 'Clay'],
        ]];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeIgnoreComments()
    {
        $source = <<<'XML'
            <?xml version="1.0"?>
            <!-- This comment should not become the root node. -->
            <people>
                <person>
                    <!-- Even if the first comment didn't become the root node, we don't
                         want this comment either. -->
                    <firstname>Benjamin</firstname>
                    <lastname>Alexandre</lastname>
                </person>
                <person>
                    <firstname>Damien</firstname>
                    <lastname>Clay</lastname>
                </person>
            </people>
            XML;

        $expected = ['person' => [
            ['firstname' => 'Benjamin', 'lastname' => 'Alexandre'],
            ['firstname' => 'Damien', 'lastname' => 'Clay'],
        ]];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeIgnoreDocumentType()
    {
        $source = <<<'XML'
            <?xml version="1.0"?>
            <!DOCTYPE people>
            <people>
                <person>
                    <firstname>Benjamin</firstname>
                    <lastname>Alexandre</lastname>
                </person>
                <person>
                    <firstname>Damien</firstname>
                    <lastname>Clay</lastname>
                </person>
            </people>
            XML;
        $expected = ['person' => [
            ['firstname' => 'Benjamin', 'lastname' => 'Alexandre'],
            ['firstname' => 'Damien', 'lastname' => 'Clay'],
        ]];
        $this->assertEquals($expected, $this->encoder->decode(
            $source,
            'xml',
            [XmlEncoder::DECODER_IGNORED_NODE_TYPES => [\XML_DOCUMENT_TYPE_NODE]]
        ));
    }

    #[DataProvider('provideDocumentsWithDocType')]
    public function testDocTypeIsRefusedBeforeParsing(string $xml)
    {
        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('Document types are not allowed.');

        $this->encoder->decode($xml, 'xml');
    }

    public static function provideDocumentsWithDocType(): iterable
    {
        $xml = '<!DOCTYPE response><response>';

        yield 'without declaration' => [$xml];
        yield 'after prolog content' => ["\xEF\xBB\xBF".'<?xml version="1.0"?><!-- comment --><?example value?>'.$xml];

        $document = '<?xml version="1.0" encoding="UTF-16"?>'.$xml;

        yield 'UTF-16LE with BOM' => ["\xFF\xFE".pack('v*', ...unpack('C*', $document))];
        yield 'UTF-16BE with BOM' => ["\xFE\xFF".pack('n*', ...unpack('C*', $document))];
        yield 'UTF-16BE with declaration' => [pack('n*', ...unpack('C*', $document))];
        yield 'UTF-32BE' => [pack('N*', ...unpack('C*', $document))];
        yield 'malformed processing instruction' => ['<?<!-- ?> -->'.$xml];
        yield 'declaration closed without question mark' => ['<?xml version="1.0">'.$xml.'?><response/></response>'];
        yield 'declaration closed without question mark, after encoding' => ['<?xml version="1.0" encoding="UTF-8" >'.$xml.'<!-- ?><response> -->'];
        yield 'EBCDIC' => ["\x4C\x6F\xA7\x94\x93\x40\xA5\x85\x99\xA2\x89\x96\x95\x7E\x7F\xF1\x4B\xF0\x7F\x6F\x6E\x4C\x5A\xC4\xD6\xC3\xE3\xE8\xD7\xC5\x40\x99\x6E\x4C\x99\x6E"];
        yield 'escape sequence in ISO-2022-JP' => ['<?xml version="1.0" encoding="ISO-2022-JP"?><!DOC'."\e(B".'TYPE response><response>'];
        yield 'long processing instruction target' => ['<?'.str_repeat('a', 50000)."\xC3\xA9 ".$xml.'<!-- ?><response> -->'];
        yield 'long processing instruction target once decoded' => ['<?xml version="1.0" encoding="ISO-8859-1"?><?'.str_repeat("\xE9", 25001).' '.$xml.'<!-- ?><response> -->'];
        yield 'too long prolog' => ['<!-- '.str_repeat('a', 50000).' --><response><![CDATA['.$xml.']]></response>'];
        yield 'UCS-4 with a byte order mark in the keyword' => [pack('N*', ...unpack('C*', '<!'))."\0\0\xFE\xFF".pack('N*', ...unpack('C*', substr($xml, 2)))];
        yield 'UCS-4 with a reversed byte order mark in the keyword' => [pack('N*', ...unpack('C*', '<!'))."\xFF\xFE\0\0".pack('V*', ...unpack('C*', substr($xml, 2)))];

        if (\function_exists('iconv') && false !== @iconv('UTF-7', 'UTF-8', '+ADw-')) {
            yield 'UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>+ADwAIQ-DOCTYPE response+AD4APA-response+AD4-'];
            yield 'UTF-7 without white space before the encoding' => ['<?xml version="1.0"encoding="UTF-7"?>+ADwAIQ-DOCTYPE response+AD4APA-response+AD4-'];
            yield 'UTF-7 after many blanks' => ['<?xml version="1.0"'.str_repeat(' ', 1000000).'encoding="UTF-7"?>+ADwAIQ-DOCTYPE response+AD4APA-response+AD4-'];
        }
    }

    #[DataProvider('provideDocumentsWithDocTypeText')]
    public function testDocTypeTextIsAllowed(string $xml)
    {
        $this->assertSame('<!DOCTYPE response>', $this->encoder->decode($xml, 'xml'));
    }

    public static function provideDocumentsWithDocTypeText(): iterable
    {
        $xml = '<!-- <!DOCTYPE response> --><?example value?><response><![CDATA[<!DOCTYPE response>]]></response>';

        yield 'UTF-8' => [$xml];
        yield 'ISO-8859-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?>'."<?ex\xE9mple value?>".$xml];
        $windows1252 = '<?xml version="1.0" encoding="Windows-1252"?>';
        if (@(new \DOMDocument())->loadXML($windows1252."<response>\x80</response>")) {
            yield 'Windows-1252' => [$windows1252."<?ex\xE9mple \x80?>".$xml];
        }
        yield 'long prolog' => ['<!-- '.str_repeat('a', 40000).' -->'.$xml];
        yield 'long prolog in ISO-8859-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?><!-- '.str_repeat("\xE9", 15000).' -->'.$xml];
        yield 'Unicode processing instruction' => ['<?exémple value?>'.$xml];
    }

    public function testDecodeUtf16WithBytesOfByteOrderMarks()
    {
        $document = pack('v*', ...unpack('C*', '<?xml version="1.0" encoding="UTF-16"?><response>')).pack('v*', 0xFEFF, 0xFE44, 0xFF, 0xFF21).pack('v*', ...unpack('C*', '</response>'));

        $this->assertSame("\u{FEFF}\u{FE44}\u{FF}\u{FF21}", $this->encoder->decode("\xFF\xFE".$document, 'xml'));
    }

    public function testDecodeOtherDeclaredEncoding()
    {
        if (!\function_exists('iconv') || false === @iconv('UTF-7', 'UTF-8', 'caf+AOk-')) {
            $this->markTestSkipped('UTF-7 conversion is not available.');
        }

        $this->assertSame("caf\xC3\xA9", $this->encoder->decode('<?xml version="1.0" encoding="UTF-7"?><response>caf+AOk-</response>', 'xml'));
    }

    #[DataProvider('provideTextsWithIgnoredNodes')]
    public function testDecodeTextWithIgnoredNodes(string|array $expected, string $source)
    {
        $this->assertSame($expected, $this->encoder->decode($source, 'xml'));
    }

    public static function provideTextsWithIgnoredNodes(): iterable
    {
        yield 'comment before the text' => [['name' => 'John'], '<user><name><!-- first name -->John</name></user>'];
        yield 'comment after the text' => [['name' => 'John'], '<user><name>John<!-- first name --></name></user>'];
        yield 'comment inside the text' => [['name' => 'John Doe'], '<user><name>John <!-- last name -->Doe</name></user>'];
        yield 'comment before a CDATA section' => [['name' => 'John & Jane'], '<user><name><!-- names --><![CDATA[John & Jane]]></name></user>'];
        yield 'comment between CDATA sections' => [['name' => 'John & Jane'], '<user><name><![CDATA[John &]]><!-- names --><![CDATA[ Jane]]></name></user>'];
        yield 'comment and attribute' => [['name' => ['@lang' => 'en', '#' => 'John']], '<user><name lang="en"><!-- first name -->John</name></user>'];
        yield 'processing instruction' => [['name' => 'John'], '<user><name><?foo bar?>John</name></user>'];
        yield 'root node' => ['John', '<name><!-- first name -->John</name>'];
        yield 'text next to an element' => [['name' => ['#text' => 'John ', 'b' => 'Doe']], '<user><name><!-- full name -->John <b>Doe</b></name></user>'];
    }

    public function testDecodeTextWithPreservedComment()
    {
        $this->assertSame(['name' => ['#comment' => ' first name ', '#text' => 'John']], $this->encoder->decode('<user><name><!-- first name -->John</name></user>', 'xml', [
            XmlEncoder::DECODER_IGNORED_NODE_TYPES => [\XML_PI_NODE],
        ]));
    }

    public function testDecodePreserveComments()
    {
        $source = <<<'XML'
            <?xml version="1.0"?>
            <people>
                <person>
                    <!-- This comment should be decoded. -->
                    <firstname>Benjamin</firstname>
                    <lastname>Alexandre</lastname>
                </person>
                <person>
                    <firstname>Damien</firstname>
                    <lastname>Clay</lastname>
                </person>
            </people>
            XML;

        $this->encoder = new XmlEncoder([
            XmlEncoder::ROOT_NODE_NAME => 'people',
            XmlEncoder::DECODER_IGNORED_NODE_TYPES => [\XML_PI_NODE],
        ]);
        $serializer = new Serializer([new CustomNormalizer()], ['xml' => new XmlEncoder()]);
        $this->encoder->setSerializer($serializer);

        $expected = ['person' => [
            ['firstname' => 'Benjamin', 'lastname' => 'Alexandre', '#comment' => ' This comment should be decoded. '],
            ['firstname' => 'Damien', 'lastname' => 'Clay'],
        ]];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeAlwaysAsCollection()
    {
        $this->encoder = new XmlEncoder([XmlEncoder::ROOT_NODE_NAME => 'response']);
        $serializer = new Serializer([new CustomNormalizer()], ['xml' => new XmlEncoder()]);
        $this->encoder->setSerializer($serializer);

        $source = <<<'XML'
            <?xml version="1.0"?>
            <order_rows nodeType="order_row" virtualEntity="true">
                <order_row>
                    <id><![CDATA[16]]></id>
                    <test><![CDATA[16]]></test>
                </order_row>
            </order_rows>
            XML;
        $expected = [
            '@nodeType' => 'order_row',
            '@virtualEntity' => 'true',
            'order_row' => [[
                'id' => [16],
                'test' => [16],
            ]],
        ];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml', ['as_collection' => true]));
    }

    public function testDecodeGivenAttributeAlwaysAsCollection()
    {
        $source = <<<'XML'
            <order_rows>
                <order_row>
                    <id>1</id>
                    <price>1200</price>
                </order_row>
            </order_rows>
            XML;
        $expected = [
            'order_row' => [
                ['id' => 1, 'price' => 1200],
            ],
        ];

        $this->assertEquals($expected, $this->encoder->decode($source, 'xml', [XmlEncoder::FORCE_COLLECTION => ['order_row']]));
        $this->assertSame(['order_row' => [['id' => ['1'], 'price' => ['1200']]]], $this->encoder->decode($source, 'xml', [XmlEncoder::FORCE_COLLECTION => ['order_row'], XmlEncoder::AS_COLLECTION => true]));
    }

    public function testDecodeForceCollectionWithMultipleChildrenSiblingsCommentsAndAttributes()
    {
        $source = <<<'XML'
            <order count="2">
                <!-- rows -->
                <id>42</id>
                <order_row>
                    <id>1</id>
                    <price>1200</price>
                    <tag>sale</tag>
                </order_row>
                <order_row>
                    <id>2</id>
                    <price>1500</price>
                </order_row>
                <total>2700</total>
            </order>
            XML;
        $expected = [
            '@count' => 2,
            'id' => '42',
            'order_row' => [
                ['id' => '1', 'price' => '1200', 'tag' => ['sale']],
                ['id' => '2', 'price' => '1500'],
            ],
            'total' => '2700',
        ];

        $this->assertSame($expected, $this->encoder->decode($source, 'xml', [XmlEncoder::FORCE_COLLECTION => ['order_row', 'tag']]));

        $singleWithCommentAndSibling = <<<'XML'
            <order>
                <!-- single row -->
                <order_row>
                    <id>1</id>
                    <tag>sale</tag>
                </order_row>
                <total>5</total>
            </order>
            XML;

        $this->assertSame([
            'order_row' => [
                ['id' => '1', 'tag' => ['sale']],
            ],
            'total' => '5',
        ], $this->encoder->decode($singleWithCommentAndSibling, 'xml', [XmlEncoder::FORCE_COLLECTION => ['order_row', 'tag']]));
    }

    public function testDecodeWithoutItemHash()
    {
        $obj = new ScalarDummy();
        $obj->xmlFoo = [
            'foo-bar' => [
                '@key' => 'value',
                'item' => ['@key' => 'key', 'key-val' => 'val'],
            ],
            'Foo' => [
                'Bar' => 'Test',
                '@Type' => 'test',
            ],
            'föo_bär' => 'a',
            'Bar' => [1, 2, 3],
            'a' => 'b',
        ];
        $expected = [
            'foo-bar' => [
                '@key' => 'value',
                'key' => ['@key' => 'key', 'key-val' => 'val'],
            ],
            'Foo' => [
                'Bar' => 'Test',
                '@Type' => 'test',
            ],
            'föo_bär' => 'a',
            'Bar' => [1, 2, 3],
            'a' => 'b',
        ];
        $xml = $this->encoder->encode($obj, 'xml');
        $this->assertEquals($expected, $this->encoder->decode($xml, 'xml'));
    }

    public function testDecodeItemWithAdditionalAttributes()
    {
        $source = '<?xml version="1.0"?>'."\n".
            '<response><item key="0" foo="bar"/><item key="1" foo="baz">qux</item><item key="2">quux</item></response>'."\n";

        $expected = [
            0 => ['@key' => 0, '@foo' => 'bar', '#' => ''],
            1 => ['@key' => 1, '@foo' => 'baz', '#' => 'qux'],
            2 => 'quux',
        ];

        $this->assertSame($expected, $this->encoder->decode($source, 'xml'));
    }

    public function testDecodeInvalidXml()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->encoder->decode('<?xml version="1.0"?><invalid><xml>', 'xml');
    }

    public function testPreventsComplexExternalEntities()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->encoder->decode('<?xml version="1.0"?><!DOCTYPE scan[<!ENTITY test SYSTEM "php://filter/read=convert.base64-encode/resource=XmlEncoderTest.php">]><scan>&test;</scan>', 'xml');
    }

    public function testDecodeEmptyXml()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid XML data, it cannot be empty.');
        $this->encoder->decode(' ', 'xml');
    }

    protected static function getXmlSource(): string
    {
        return '<?xml version="1.0"?>'."\n".
            '<response>'.
            '<foo>foo</foo>'.
            '<bar>a</bar><bar>b</bar>'.
            '<baz><key>val</key><key2>val</key2><item key="A B">bar</item>'.
            '<item><title>title1</title></item><item><title>title2</title></item>'.
            '<Barry><FooBar id="1"><Baz>Ed</Baz></FooBar></Barry></baz>'.
            '<qux>1</qux>'.
            '</response>'."\n";
    }

    protected static function getNamespacedXmlSource(): string
    {
        return '<?xml version="1.0"?>'."\n".
            '<response xmlns="http://www.w3.org/2005/Atom" xmlns:app="http://www.w3.org/2007/app" xmlns:media="http://search.yahoo.com/mrss/" xmlns:gd="http://schemas.google.com/g/2005" xmlns:yt="http://gdata.youtube.com/schemas/2007">'.
            '<qux>1</qux>'.
            '<app:foo>foo</app:foo>'.
            '<yt:bar>a</yt:bar><yt:bar>b</yt:bar>'.
            '<media:baz><media:key>val</media:key><media:key2>val</media:key2><item key="A B">bar</item>'.
            '<item><title>title1</title></item><item><title>title2</title></item>'.
            '<Barry size="large"><FooBar gd:id="1"><Baz>Ed</Baz></FooBar></Barry></media:baz>'.
            '</response>'."\n";
    }

    protected static function getNamespacedArray(): array
    {
        return [
            '@xmlns' => 'http://www.w3.org/2005/Atom',
            '@xmlns:app' => 'http://www.w3.org/2007/app',
            '@xmlns:media' => 'http://search.yahoo.com/mrss/',
            '@xmlns:gd' => 'http://schemas.google.com/g/2005',
            '@xmlns:yt' => 'http://gdata.youtube.com/schemas/2007',
            'qux' => '1',
            'app:foo' => 'foo',
            'yt:bar' => ['a', 'b'],
            'media:baz' => [
                'media:key' => 'val',
                'media:key2' => 'val',
                'A B' => 'bar',
                'item' => [
                    [
                        'title' => 'title1',
                    ],
                    [
                        'title' => 'title2',
                    ],
                ],
                'Barry' => [
                    '@size' => 'large',
                    'FooBar' => [
                        'Baz' => 'Ed',
                        '@gd:id' => 1,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return Dummy
     */
    protected static function getObject(): object
    {
        $obj = new Dummy();
        $obj->foo = 'foo';
        $obj->bar = ['a', 'b'];
        $obj->baz = ['key' => 'val', 'key2' => 'val', 'A B' => 'bar', 'item' => [['title' => 'title1'], ['title' => 'title2']], 'Barry' => ['FooBar' => ['Baz' => 'Ed', '@id' => 1]]];
        $obj->qux = '1';

        return $obj;
    }

    public function testEncodeXmlWithBoolValue()
    {
        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response><foo>1</foo><bar>0</bar></response>

            XML;

        $actualXml = $this->encoder->encode(['foo' => true, 'bar' => false], 'xml');

        $this->assertEquals($expectedXml, $actualXml);
    }

    public function testEncodeXmlWithBooleanRepr()
    {
        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response active="true"><foo>true</foo><bar>false</bar></response>

            XML;

        $actualXml = $this->encoder->encode(['@active' => true, 'foo' => true, 'bar' => false], 'xml', [XmlEncoder::BOOLEAN_REPR => ['true', 'false']]);

        $this->assertEquals($expectedXml, $actualXml);
    }

    public function testEncodeXmlWithCustomBooleanRepr()
    {
        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response enabled="yes"><foo>yes</foo><bar>no</bar></response>

            XML;

        $encoder = new XmlEncoder([XmlEncoder::BOOLEAN_REPR => ['yes', 'no']]);
        $actualXml = $encoder->encode(['@enabled' => true, 'foo' => true, 'bar' => false], 'xml');

        $this->assertEquals($expectedXml, $actualXml);
    }

    public function testEncodeScalarRootBooleanWithBooleanRepr()
    {
        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response>true</response>

            XML;

        $actualXml = $this->encoder->encode(true, 'xml', [XmlEncoder::BOOLEAN_REPR => ['true', 'false']]);

        $this->assertEquals($expectedXml, $actualXml);
    }

    public function testEncodeBooleansAsIntegersByDefault()
    {
        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response active="1"><foo>1</foo><bar>0</bar></response>

            XML;

        $actualXml = $this->encoder->encode(['@active' => true, 'foo' => true, 'bar' => false], 'xml');

        $this->assertEquals($expectedXml, $actualXml);
    }

    #[DataProvider('provideInvalidBooleanRepr')]
    public function testEncodeWithInvalidBooleanReprThrows(mixed $booleanRepr)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "xml_boolean_repr" context option must be a list of the two non-empty strings representing true and false, e.g. ["true", "false"].');

        $this->encoder->encode(['foo' => true], 'xml', [XmlEncoder::BOOLEAN_REPR => $booleanRepr]);
    }

    public static function provideInvalidBooleanRepr(): iterable
    {
        yield 'not an array' => ['true'];
        yield 'one element' => [['true']];
        yield 'three elements' => [['true', 'false', 'maybe']];
        yield 'non-string elements' => [[1, 0]];
        yield 'associative array' => [['true' => 'yes', 'false' => 'no']];
        yield 'empty true' => [['', 'no']];
        yield 'empty false' => [['yes', '']];
    }

    public function testEncodeXmlWithBooleanReprDisabledInContext()
    {
        $encoder = new XmlEncoder([XmlEncoder::BOOLEAN_REPR => ['yes', 'no']]);

        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response active="1"><foo>0</foo></response>

            XML;

        $actualXml = $encoder->encode(['@active' => true, 'foo' => false], 'xml', [XmlEncoder::BOOLEAN_REPR => null]);

        $this->assertEquals($expectedXml, $actualXml);
    }

    public function testEncodeXmlWithDomNodeValue()
    {
        $expectedXml = <<<'XML'
            <?xml version="1.0"?>
            <response><foo>bar</foo><bar>foo &amp; bar</bar></response>

            XML;
        $document = new \DOMDocument();

        $actualXml = $this->encoder->encode(['foo' => $document->createTextNode('bar'), 'bar' => $document->createTextNode('foo & bar')], 'xml');

        $this->assertEquals($expectedXml, $actualXml);
    }

    public function testEncodeXmlWithDateTimeObjectValue()
    {
        $xmlEncoder = $this->createXmlEncoderWithDateTimeNormalizer();

        $actualXml = $xmlEncoder->encode(['dateTime' => new \DateTimeImmutable($this->exampleDateTimeString)], 'xml');

        $this->assertEquals($this->createXmlWithDateTime(), $actualXml);
    }

    public function testEncodeXmlWithDateTimeObjectField()
    {
        $xmlEncoder = $this->createXmlEncoderWithDateTimeNormalizer();

        $actualXml = $xmlEncoder->encode(['foo' => ['@dateTime' => new \DateTimeImmutable($this->exampleDateTimeString)]], 'xml');

        $this->assertEquals($this->createXmlWithDateTimeField(), $actualXml);
    }

    public function testNotEncodableValueExceptionMessageForAResource()
    {
        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('An unexpected value could not be serialized: "stream" resource');

        (new XmlEncoder())->encode(tmpfile(), 'xml');
    }

    #[DataProvider('provideObjectDataWithoutSerializer')]
    public function testEncodeObjectWithoutSerializer(array|object $data, string $method)
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage(\sprintf('The serializer needs to be set to allow "%s::%s()" to be used with object data.', XmlEncoder::class, $method));

        (new XmlEncoder())->encode($data, 'xml');
    }

    public static function provideObjectDataWithoutSerializer(): iterable
    {
        yield 'root' => [new \stdClass(), 'buildXml'];
        yield 'element' => [['foo' => new \stdClass()], 'selectNodeType'];
        yield 'attribute' => [['foo' => ['@bar' => new \stdClass(), '#' => 'Test']], 'buildXml'];
    }

    public function testReentrantXmlEncoder()
    {
        $envelope = new EnvelopeObject();
        $message = new EnvelopedMessage();
        $message->text = 'Symfony is great';
        $envelope->message = $message;

        $encoder = $this->createXmlEncoderWithEnvelopeNormalizer();
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><message>PD94bWwgdmVyc2lvbj0iMS4wIj8+CjxyZXNwb25zZT48dGV4dD5TeW1mb255IGlzIGdyZWF0PC90ZXh0PjwvcmVzcG9uc2U+Cg==</message></response>

            XML;

        $this->assertSame($expected, $encoder->encode($envelope, 'xml'));
    }

    public function testEncodeComment()
    {
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><!-- foo --></response>

            XML;

        $data = ['#comment' => ' foo '];

        $this->assertEquals($expected, $this->encoder->encode($data, 'xml'));
    }

    public function testEncodeCommentWithHyphens()
    {
        $this->assertSame('<?xml version="1.0"?>'."\n".'<response><!-- - foo-bar > --></response>'."\n", $this->encoder->encode(['#comment' => ' - foo-bar > '], 'xml'));
    }

    public function testEncodeSeveralDecodedComments()
    {
        $encoder = new XmlEncoder([XmlEncoder::DECODER_IGNORED_NODE_TYPES => []]);
        $xml = '<?xml version="1.0"?>'."\n".'<response><!-- foo --><!-- bar --><name>Benjamin</name></response>'."\n";

        $data = $encoder->decode($xml, 'xml');

        $this->assertSame(['#comment' => [' foo ', ' bar '], 'name' => 'Benjamin'], $data);
        $this->assertSame($xml, $encoder->encode($data, 'xml'));
    }

    #[DataProvider('provideCommentsThatAreNotWellFormed')]
    public function testEncodeCommentThatIsNotWellFormed(string $comment)
    {
        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('An XML comment cannot contain "--" nor end with "-".');

        $this->encoder->encode(['metadata' => ['#comment' => $comment], 'role' => 'user'], 'xml');
    }

    public static function provideCommentsThatAreNotWellFormed(): iterable
    {
        yield 'end of comment' => [' --></metadata><role>admin</role><metadata><!--'];
        yield 'double hyphen' => ['foo--bar'];
        yield 'trailing hyphen' => ['foo-'];
    }

    public function testEncodeWithoutPi()
    {
        $encoder = new XmlEncoder([
            XmlEncoder::ROOT_NODE_NAME => 'response',
            XmlEncoder::ENCODER_IGNORED_NODE_TYPES => [\XML_PI_NODE],
        ]);

        $expected = '<response/>';

        $this->assertEquals($expected, $encoder->encode([], 'xml'));
    }

    public function testEncodeWithoutComment()
    {
        $encoder = new XmlEncoder([
            XmlEncoder::ROOT_NODE_NAME => 'response',
            XmlEncoder::ENCODER_IGNORED_NODE_TYPES => [\XML_COMMENT_NODE],
        ]);

        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response/>

            XML;

        $data = ['#comment' => ' foo '];

        $this->assertEquals($expected, $encoder->encode($data, 'xml'));
    }

    public function testEncodeNan()
    {
        $value = \NAN;

        $expected = '<?xml version="1.0"?>'."\n".
            '<response>NAN</response>'."\n";

        $this->assertEquals($expected, $this->encoder->encode($value, 'xml'));
    }

    public function testEncodeInfinite()
    {
        $value = \INF;

        $expected = '<?xml version="1.0"?>'."\n".
            '<response>INF</response>'."\n";

        $this->assertEquals($expected, $this->encoder->encode($value, 'xml'));
    }

    private function createXmlEncoderWithEnvelopeNormalizer(): XmlEncoder
    {
        $normalizers = [
            $envelopeNormalizer = new EnvelopeNormalizer(),
            new EnvelopedMessageNormalizer(),
        ];

        $encoder = new XmlEncoder();
        $serializer = new Serializer($normalizers, ['xml' => $encoder]);
        $encoder->setSerializer($serializer);
        $envelopeNormalizer->setSerializer($serializer);

        return $encoder;
    }

    private function createXmlEncoderWithDateTimeNormalizer(): XmlEncoder
    {
        $encoder = new XmlEncoder();
        $serializer = new Serializer([$this->createMockDateTimeNormalizer()], ['xml' => new XmlEncoder()]);
        $encoder->setSerializer($serializer);

        return $encoder;
    }

    private function createMockDateTimeNormalizer(): MockObject&NormalizerInterface
    {
        $mock = $this->createMock(NormalizerInterface::class);

        $mock
            ->expects($this->once())
            ->method('normalize')
            ->with(new \DateTimeImmutable($this->exampleDateTimeString), 'xml', [])
            ->willReturn($this->exampleDateTimeString);

        $mock
            ->expects($this->once())
            ->method('getSupportedTypes')
            ->willReturn([\DateTimeImmutable::class => true]);

        $mock
            ->expects($this->once())
            ->method('supportsNormalization')
            ->with(new \DateTimeImmutable($this->exampleDateTimeString), 'xml')
            ->willReturn(true);

        return $mock;
    }

    private function createXmlWithDateTime(): string
    {
        return \sprintf('<?xml version="1.0"?>
<response><dateTime>%s</dateTime></response>
', $this->exampleDateTimeString);
    }

    private function createXmlWithDateTimeField(): string
    {
        return \sprintf('<?xml version="1.0"?>
<response><foo dateTime="%s"/></response>
', $this->exampleDateTimeString);
    }

    public function testEncodeIgnoringEmptyAttribute()
    {
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response>Test</response>

            XML;

        $data = ['#' => 'Test', '@attribute' => '', '@attribute2' => null];

        $this->assertEquals($expected, $this->encoder->encode($data, 'xml', ['ignore_empty_attributes' => true]));
    }

    public function testEncodeNullAttributeAsEmptyString()
    {
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><foo bar="" baz="1">Test</foo></response>

            XML;

        $data = ['foo' => ['@bar' => null, '@baz' => 1, '#' => 'Test']];

        $this->assertSame($expected, $this->encoder->encode($data, 'xml'));
        $this->assertSame($expected, (new XmlEncoder())->encode($data, 'xml'));
    }

    public function testEncodeDecodedEmptyDefaultNamespace()
    {
        $data = $this->encoder->decode('<response xmlns=""><foo>1</foo></response>', 'xml');

        $this->assertSame([
            'foo' => '1',
            '@xmlns' => null,
        ], $data);
        $this->assertSame('<?xml version="1.0"?>'."\n".'<response xmlns=""><foo>1</foo></response>'."\n", $this->encoder->encode($data, 'xml'));
    }

    public function testEncodeArrayWithInvalidElementNameAsItem()
    {
        $source = [
            'A B' => ['foo' => 'bar'],
            '1st' => ['baz', 'qux'],
        ];
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><item key="A B"><foo>bar</foo></item><item key="1st"><item key="0">baz</item><item key="1">qux</item></item></response>

            XML;

        $this->assertSame($expected, $this->encoder->encode($source, 'xml'));
    }

    public function testEncodeArrayWithValidXmlNameAsElement()
    {
        // isElementNameValid() rejects these names, but XML allows combining marks and U+00B7 after the first character
        $source = [
            'नाम' => ['foo' => 'bar'],
            'a·b' => ['baz', 'qux'],
        ];
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><नाम><foo>bar</foo></नाम><a·b>baz</a·b><a·b>qux</a·b></response>

            XML;

        $this->assertSame($expected, $this->encoder->encode($source, 'xml'));
    }

    public function testEncodeNameRejectedByDomAsItem()
    {
        // \pL matches these letters, but XML names don't allow them
        $source = [
            'µ' => 'foo',
            'ª' => ['bar' => 'baz'],
            "a\n" => 'qux',
            '@º' => 'quux',
        ];
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><item key="&#xB5;">foo</item><item key="&#xAA;"><bar>baz</bar></item><item key="a&#10;">qux</item><item key="@&#xBA;">quux</item></response>

            XML;

        $this->assertSame($expected, $this->encoder->encode($source, 'xml'));
    }

    public function testEncodeNameThatIsNotQualifiedAsItem()
    {
        $source = [
            ':a' => ['foo' => 'bar'],
            'b:' => 'baz',
            'c:d:e' => 'qux',
            'f:1' => 'quux',
            '@g:' => 'corge',
        ];
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><item key=":a"><foo>bar</foo></item><item key="b:">baz</item><item key="c:d:e">qux</item><item key="f:1">quux</item><item key="@g:">corge</item></response>

            XML;

        $this->assertSame($expected, $xml = $this->encoder->encode($source, 'xml'));
        $this->assertSame([':a' => ['@key' => ':a', 'foo' => 'bar']] + $source, $this->encoder->decode($xml, 'xml'));
    }

    public function testEncodePrefixedNameAsElement()
    {
        $source = [
            '@xmlns:a' => 'urn:a',
            'a:b' => 'foo',
            'a:नाम' => ['bar' => 'baz'],
            'a:ヽ' => 'qux',
            'xml:lang' => 'en',
        ];
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response xmlns:a="urn:a"><a:b>foo</a:b><a:नाम><bar>baz</bar></a:नाम><a:ヽ>qux</a:ヽ><xml:lang>en</xml:lang></response>

            XML;

        $this->assertSame($expected, $xml = $this->encoder->encode($source, 'xml'));
        $this->assertEquals($source, $this->encoder->decode($xml, 'xml'));
    }

    public function testEncodeArrayAsItem()
    {
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><person><item key="0"><firstname>Benjamin</firstname><lastname>Alexandre</lastname></item><item key="1"><firstname>Damien</firstname><lastname>Clay</lastname></item></person></response>

            XML;
        $source = ['person' => [
            ['@key' => 0, 'firstname' => 'Benjamin', 'lastname' => 'Alexandre'],
            ['@key' => 1, 'firstname' => 'Damien', 'lastname' => 'Clay'],
        ]];

        $this->assertSame($expected, $this->encoder->encode($source, 'xml', [
            XmlEncoder::PRESERVE_NUMERIC_KEYS => true,
        ]));
    }

    public function testDecodeArrayAsItem()
    {
        $source = <<<'XML'
            <?xml version="1.0"?>
            <response>
                <person>
                    <item key="0">
                        <firstname>Benjamin</firstname>
                        <lastname>Alexandre</lastname>
                    </item>
                    <item key="1">
                        <firstname>Damien</firstname>
                        <lastname>Clay</lastname>
                    </item>
                </person>
            </response>
            XML;
        $expected = ['person' => [
            ['@key' => 0, 'firstname' => 'Benjamin', 'lastname' => 'Alexandre'],
            ['@key' => 1, 'firstname' => 'Damien', 'lastname' => 'Clay'],
        ]];

        $this->assertSame($expected, $this->encoder->decode($source, 'xml', [
            XmlEncoder::PRESERVE_NUMERIC_KEYS => true,
        ]));
    }

    public function testNumericStringKeysSurviveXmlRoundTrip()
    {
        $data = ['1.1' => 'first', '1.2' => 'second', '1e2' => 'third', 100 => 'fourth'];

        $this->assertSame($data, $this->encoder->decode($this->encoder->encode($data, 'xml'), 'xml'));
    }

    public function testEncodeEmptyArrayWithoutPreservingKeys()
    {
        $source = ['person' => []];
        $expected = <<<'XML'
            <?xml version="1.0"?>
            <response><person/></response>

            XML;

        $this->assertSame($expected, $this->encoder->encode($source, 'xml'));
    }
}
