<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Util\Exception\InvalidXmlException;
use Symfony\Component\Config\Util\Exception\XmlParsingException;
use Symfony\Component\Config\Util\XmlUtils;

class XmlUtilsTest extends TestCase
{
    public function testLoadFile()
    {
        $fixtures = __DIR__.'/../Fixtures/Util/';

        try {
            XmlUtils::loadFile($fixtures);
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not a file', $e->getMessage());
        }

        try {
            XmlUtils::loadFile($fixtures.'non_existing.xml');
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not a file', $e->getMessage());
        }

        try {
            XmlUtils::loadFile($fixtures.'invalid.xml');
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ERROR ', $e->getMessage());
        }

        try {
            XmlUtils::loadFile($fixtures.'document_type.xml');
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Document types are not allowed', $e->getMessage());
        }

        try {
            XmlUtils::loadFile($fixtures.'invalid_schema.xml', $fixtures.'schema.xsd');
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ERROR 1845', $e->getMessage());
        }

        try {
            XmlUtils::loadFile($fixtures.'invalid_schema.xml', 'invalid_callback_or_file');
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid XSD file: "invalid_callback_or_file".', $e->getMessage());
        }

        $mock = $this->createMock(Validator::class);
        $mock->expects($this->exactly(2))->method('validate')
            ->willReturn(false, true);

        try {
            XmlUtils::loadFile($fixtures.'valid.xml', [$mock, 'validate']);
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression('/The XML file ".+" is not valid\./', $e->getMessage());
        }

        $this->assertInstanceOf(\DOMDocument::class, XmlUtils::loadFile($fixtures.'valid.xml', [$mock, 'validate']));
        $this->assertSame([], libxml_get_errors());
    }

    #[Group('not-root')]
    public function testLoadUnreadableFile()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('chmod is not supported on Windows');
        }

        $notReadableFile = sys_get_temp_dir().'/sf_config_'.hash('xxh32', __FILE__).'.xml';
        touch($notReadableFile);

        try {
            chmod($notReadableFile, 0o00);
            XmlUtils::loadFile($notReadableFile);
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            unlink($notReadableFile);
            $this->assertStringContainsString('is not readable', $e->getMessage());
        }
    }

    public function testParseWithInvalidValidatorCallable()
    {
        $fixtures = __DIR__.'/../Fixtures/Util/';

        $mock = $this->createMock(Validator::class);
        $mock->expects($this->once())->method('validate')->willReturn(false);

        $this->expectException(InvalidXmlException::class);
        $this->expectExceptionMessage('The XML is not valid');

        XmlUtils::parse(file_get_contents($fixtures.'valid.xml'), [$mock, 'validate']);
    }

    public function testLoadFileWithInternalErrorsEnabled()
    {
        $internalErrors = libxml_use_internal_errors(true);

        $this->assertSame([], libxml_get_errors());
        $this->assertInstanceOf(\DOMDocument::class, XmlUtils::loadFile(__DIR__.'/../Fixtures/Util/invalid_schema.xml'));
        $this->assertSame([], libxml_get_errors());

        libxml_clear_errors();
        libxml_use_internal_errors($internalErrors);
    }

    #[DataProvider('getDataForConvertDomToArray')]
    public function testConvertDomToArray($expected, string $xml, bool $root = false, bool $checkPrefix = true)
    {
        $dom = new \DOMDocument();
        $dom->loadXML($root ? $xml : '<root>'.$xml.'</root>');

        $this->assertSame($expected, XmlUtils::convertDomElementToArray($dom->documentElement, $checkPrefix));
    }

    public static function getDataForConvertDomToArray(): array
    {
        return [
            [null, ''],
            ['bar', 'bar'],
            [['bar' => 'foobar'], '<foo bar="foobar" />', true],
            [['foo' => null], '<foo />'],
            [['foo' => 'bar'], '<foo>bar</foo>'],
            [['foo' => ['foo' => 'bar']], '<foo foo="bar"/>'],
            [['foo' => ['foo' => 0]], '<foo><foo>0</foo></foo>'],
            [['foo' => ['foo' => 'bar']], '<foo><foo>bar</foo></foo>'],
            [['foo' => ['foo' => 'bar', 'value' => 'text']], '<foo foo="bar">text</foo>'],
            [['foo' => ['attr' => 'bar', 'foo' => 'text']], '<foo attr="bar"><foo>text</foo></foo>'],
            [['foo' => ['bar', 'text']], '<foo>bar</foo><foo>text</foo>'],
            [['foo' => [['foo' => 'bar'], ['foo' => 'text']]], '<foo foo="bar"/><foo foo="text" />'],
            [['foo' => ['foo' => ['bar', 'text']]], '<foo foo="bar"><foo>text</foo></foo>'],
            [['foo' => 'bar'], '<foo><!-- Comment -->bar</foo>'],
            [['foo' => 'text'], '<foo xmlns:h="http://www.example.org/bar" h:bar="bar">text</foo>'],
            [['foo' => ['bar' => 'bar', 'value' => 'text']], '<foo xmlns:h="http://www.example.org/bar" h:bar="bar">text</foo>', false, false],
            [['attr' => 1, 'b' => 'hello'], '<foo:a xmlns:foo="http://www.example.org/foo" xmlns:h="http://www.example.org/bar" attr="1" h:bar="bar"><foo:b>hello</foo:b><h:c>2</h:c></foo:a>', true],
        ];
    }

    public function testConvertDomToArrayWithConsecutiveCdataSections()
    {
        $dom = new \DOMDocument();
        $dom->loadXML('<root><foo/><bar baz="1"/></root>');
        foreach ($dom->documentElement->childNodes as $node) {
            $node->appendChild($dom->createCDATASection(' a[b[0]]'));
            $node->appendChild($dom->createCDATASection('> 1 '));
        }

        $this->assertSame(['foo' => 'a[b[0]]> 1', 'bar' => ['baz' => 1, 'value' => 'a[b[0]]> 1']], XmlUtils::convertDomElementToArray($dom->documentElement));
    }

    #[DataProvider('getDataForPhpize')]
    public function testPhpize($expected, string $value)
    {
        $this->assertSame($expected, XmlUtils::phpize($value));
    }

    public static function getDataForPhpize(): array
    {
        return [
            ['', ''],
            [null, 'null'],
            [true, 'true'],
            [false, 'false'],
            [null, 'Null'],
            [true, 'True'],
            [false, 'False'],
            [0, '0'],
            [1, '1'],
            [-1, '-1'],
            [0o777, '0777'],
            [-511, '-0777'],
            ['0877', '0877'],
            [255, '0xFF'],
            [100.0, '1e2'],
            [-120.0, '-1.2E2'],
            [-10100.1, '-10100.1'],
            ['-10,100.1', '-10,100.1'],
            ['1234 5678 9101 1121 3141', '1234 5678 9101 1121 3141'],
            ['1,2,3,4', '1,2,3,4'],
            ['11,22,33,44', '11,22,33,44'],
            ['11,222,333,4', '11,222,333,4'],
            ['1,222,333,444', '1,222,333,444'],
            ['11,222,333,444', '11,222,333,444'],
            ['111,222,333,444', '111,222,333,444'],
            ['1111,2222,3333,4444,5555', '1111,2222,3333,4444,5555'],
            ['foo', 'foo'],
            [6, '0b0110'],
            ['0b102', '0b102'],
            ['0x', '0x'],
            ['0xFFg', '0xFFg'],
        ];
    }

    public function testLoadEmptyXmlFile()
    {
        $file = __DIR__.'/../Fixtures/foo.xml';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('File "%s" does not contain valid XML, it is empty.', $file));

        XmlUtils::loadFile($file);
    }

    // test for issue https://github.com/symfony/symfony/issues/9731
    public function testLoadWrongEmptyXMLWithErrorHandler()
    {
        $errorReporting = error_reporting(-1);

        set_error_handler(static function ($errno, $errstr) {
            throw new \Exception($errstr, $errno);
        });

        $file = __DIR__.'/../Fixtures/foo.xml';
        try {
            try {
                XmlUtils::loadFile($file);
                $this->fail('An exception should have been raised');
            } catch (\InvalidArgumentException $e) {
                $this->assertEquals(\sprintf('File "%s" does not contain valid XML, it is empty.', $file), $e->getMessage());
            }
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
        }

        // should not throw an exception
        XmlUtils::loadFile(__DIR__.'/../Fixtures/Util/valid.xml', __DIR__.'/../Fixtures/Util/schema.xsd');
    }

    #[DataProvider('provideDocumentsWithDocType')]
    public function testParseRefusesDocumentTypesBeforeLoadingThem(string $content)
    {
        $this->expectException(XmlParsingException::class);
        $this->expectExceptionMessageMatches('/^Document types are not allowed\.$/');

        XmlUtils::parse($content);
    }

    public static function provideDocumentsWithDocType(): iterable
    {
        $xml = '<!DOCTYPE root [<!BOGUS>]><root/>';

        yield 'without declaration' => [$xml];
        yield 'after prolog content' => ["\xEF\xBB\xBF".'<?xml version="1.0"?><!-- comment --><?example value?>'.$xml];

        $document = '<?xml version="1.0" encoding="UTF-16"?>'.$xml;

        yield 'UTF-16LE with BOM' => ["\xFF\xFE".pack('v*', ...unpack('C*', $document))];
        yield 'UTF-16BE with declaration' => [pack('n*', ...unpack('C*', $document))];
    }

    public function testParseAllowsDocumentTypesInText()
    {
        $dom = XmlUtils::parse('<!-- <!DOCTYPE root> --><root><![CDATA[<!DOCTYPE root>]]></root>');

        $this->assertSame('<!DOCTYPE root>', $dom->documentElement->textContent);
    }

    public function testParseDoesNotResolveExternalEntities()
    {
        // the target is not well-formed on its own, so expanding it would abort the parsing
        $target = __DIR__.'/../Fixtures/Util/invalid.xml';
        $parts = explode('/', ltrim(str_replace('\\', '/', $target), '/'));
        $drive = '\\' === \DIRECTORY_SEPARATOR ? array_shift($parts).'/' : '';
        $uri = 'file:///'.$drive.implode('/', \array_map('rawurlencode', $parts));
        $content = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "'.$uri.'">]><root>&xxe;</root>';

        $internalErrors = libxml_use_internal_errors(true);

        try {
            XmlUtils::parse($content);
            $this->fail('An exception should have been raised.');
        } catch (XmlParsingException $e) {
            // the document is rejected for carrying a doctype, not for failing DTD validation,
            // which means the doctype was never processed and the entity was never resolved
            $this->assertSame('Document types are not allowed.', $e->getMessage());
            $this->assertTrue(!libxml_get_errors(), 'The external entity should not have been resolved.');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }
}

interface Validator
{
    public function validate();
}
