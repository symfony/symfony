<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Constraints;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Validator\Constraints\Xml;
use Symfony\Component\Validator\Constraints\XmlValidator;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Symfony\Component\Validator\Tests\Constraints\Fixtures\StringableValue;

#[RequiresPhpExtension('simplexml')]
#[RequiresPhpExtension('dom')]
class XmlValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): XmlValidator
    {
        return new XmlValidator();
    }

    #[DataProvider('getValidXmlFormatValues')]
    #[RequiresPhpExtension('iconv')]
    public function testValidXmlFormatValue($value)
    {
        $this->validate($value, new Xml());
        $this->assertNoViolation();
    }

    public static function getValidXmlFormatValues(): array
    {
        return [
            ['<?xml version="1.0" encoding="utf-8" ?><code></code>'],
            ['<code></code>'],
            ['<test/>'],
            ['<!DOCTYPE test SYSTEM "test.dtd"><test/>'],
            ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="UTF-8"?><test/>'],
            ['<?xml version="1.0" encoding="ISO-8859-1"?><test>'."\xE9".'</test>'],
            ['<?xml version="1.0" encoding="ISO-2022-JP"?><test>'."\e\$B\x46\x7C\x4B\x5C\e(B".'</test>'],
            [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE test SYSTEM "test.dtd"><test/>', 'UTF-16LE', 'UTF-8')],
            [file_get_contents(__DIR__.'/Fixtures/example.xml')],
            [new StringableValue('<test>test</test>')],
        ];
    }

    #[DataProvider('getInvalidXmlFormatValues')]
    public function testInvalidXmlFormatValue($value)
    {
        $constraint = new Xml(formatMessage: 'myMessage');
        $this->validate($value, $constraint);
        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"'.$value.'"')
            ->setCode(Xml::INVALID_XML_ERROR)
            ->assertRaised();
    }

    public static function getInvalidXmlFormatValues(): array
    {
        return [
            ['test'],
            ['<?xml version="1" ?><code></code>'],
            ['<?xml version="1.0" encoding="" ?>'],
            ['<test><test>'],
            ['<test><test/'],
            ['<test>'],
            ['</test>'],
            ['<test><test/>'],
        ];
    }

    #[DataProvider('getValuesWithMarkupDeclarations')]
    #[RequiresPhpExtension('iconv')]
    public function testMarkupDeclarationsAreInvalidBeforeLibxml212($value)
    {
        if (\LIBXML_VERSION >= 21200) {
            $this->markTestSkipped('libxml 2.12+ limits the cost of entities and attribute defaults.');
        }

        $this->testInvalidXmlFormatValue($value);
    }

    public static function getValuesWithMarkupDeclarations(): array
    {
        return [
            ['<!DOCTYPE test [<!ENTITY x "x">]><test>&x;</test>'],
            ['<!DOCTYPE test [<!ATTLIST test a CDATA "b">]><test/>'],
            [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE test [<!ENTITY x "x">]><test>&x;</test>', 'UTF-16LE', 'UTF-8')],
            ['<?xml version="1.0" encoding="UTF-16LE"'.mb_convert_encoding('?><!DOCTYPE test [<!ENTITY x "x">]><test>&x;</test>', 'UTF-16LE', 'UTF-8')],
            [mb_convert_encoding('<?xml version="1.0"?><!DOCTYPE test [<!ENTITY x "x">]><test>&x;</test>', 'UTF-32BE', 'UTF-8')],
            ['<?xml version="1.0" encoding="ISO-2022-JP"?><!DOCTYPE test [<!ATT'."\e(B".'LIST test a CDATA "b">]><test/>'],
            ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="ISO-2022-JP"?><!DOCTYPE test [<!ENT'."\e(B".'ITY x "x">]><test>&x;</test>'],
            ['<?xml version="1.0" encoding="ISO-2022-KR"?>'."\e$)C".'<!DOCTYPE test [<!ENT'."\x0F".'ITY x "x">]><test>&x;</test>'],
            ['<?xml version="1.0" encoding="UTF-7"?>+ADwAIQ-DOCTYPE test +AFsAPAAh-ENTITY x +ACI-x+ACIAPgBdAD4APA-test+AD4AJg-x+ADsAPA-/test+AD4-'],
            ['<?xml version="1.0" encoding="IBM037"'."\x6F\x6E\x4C\x5A\xC4\xD6\xC3\xE3\xE8\xD7\xC5\x40\x81\x40\xBA\x4C\x5A\xC5\xD5\xE3\xC9\xE3\xE8\x40\xA7\x40\x7F\xA7\x7F\x6E\xBB\x6E\x4C\x81\x6E\x50\xA7\x5E\x4C\x61\x81\x6E"],
            ["\x4C\x6F\xA7\x94\x93\x40\xA5\x85\x99\xA2\x89\x96\x95\x7E\x7F\xF1\x4B\xF0\x7F\x6F\x6E\x4C\x81\x61\x6E"],
            ["\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16BE"?><test/>', 'UTF-16LE', 'UTF-8')],
        ];
    }

    #[DataProvider('getValuesWithByteOrderMarksInKeywords')]
    public function testMarkupDeclarationsAreFoundBehindByteOrderMarks(string $value)
    {
        $this->assertTrue((new \ReflectionMethod(XmlValidator::class, 'hasMarkupDeclarations'))->invoke(null, $value));
    }

    public static function getValuesWithByteOrderMarksInKeywords(): iterable
    {
        $utf32 = static fn (string $value): string => mb_convert_encoding($value, 'UTF-32BE', 'UTF-8');

        yield 'document type' => [$utf32('<!')."\0\0\xFE\xFF".$utf32('DOCTYPE test [<!ENTITY x "x">]><test>&x;</test>')];
        yield 'attribute list' => [$utf32('<!DOCTYPE test [<!')."\0\0\xFE\xFF".$utf32('ATTLIST test a CDATA "b">]><test/>')];
        yield 'entity' => [$utf32('<?xml version="1.0"?><!DOCTYPE test [<!ENT')."\0\0\xFE\xFF".$utf32('ITY x "x">]><test>&x;</test>')];
    }

    public function testMarkupDeclarationsAreValidSinceLibxml212()
    {
        if (\LIBXML_VERSION < 21200) {
            $this->markTestSkipped('Requires libxml 2.12+.');
        }

        $this->validate('<!DOCTYPE test [<!ENTITY x "x"><!ATTLIST test a CDATA "b">]><test>&x;</test>', new Xml());

        $this->assertNoViolation();
    }

    #[DataProvider('getAmplifyingValues')]
    public function testAmplifyingValuesAreInvalid($value)
    {
        $this->testInvalidXmlFormatValue($value);
    }

    public static function getAmplifyingValues(): iterable
    {
        yield 'parameter entity' => ['<!DOCTYPE r [<!ENTITY % a "'.str_repeat('<!--c-->', 800).'">'.str_repeat('%a;', 2000).']><r/>'];
        yield 'attribute defaults' => ['<!DOCTYPE r ['.implode('', array_map(static fn ($i): string => '<!ATTLIST e a'.$i.' CDATA "v">', range(1, 500))).']><r>'.str_repeat('<e/>', 500).'</r>'];
    }

    public function testValidXmlSchema()
    {
        $xml = file_get_contents(__DIR__.'/Fixtures/example.xml');

        $constraint = new Xml(schemaPath: __DIR__.'/Fixtures/example.xsd');

        $this->validate($xml, $constraint);
        $this->assertNoViolation();
    }

    public function testInvalidXmlSchema()
    {
        // Missing the required <author> element
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <book>
              <title>The Title</title>
            </book>
            XML;

        $constraint = new Xml(schemaPath: __DIR__.'/Fixtures/example.xsd');

        $this->validate($xml, $constraint);

        // Since the exact error message depends on libxml, we'll just check that a violation was raised
        // with the correct error code
        $violations = $this->context->getViolations();
        $this->assertCount(1, $violations);
        $this->assertEquals(Xml::INVALID_SCHEMA_ERROR, $violations[0]->getCode());
    }

    public function testXmlSchemaWithFlags()
    {
        $xml = file_get_contents(__DIR__.'/Fixtures/example.xml');

        // Use LIBXML_NONET flag to disallow network access during validation
        $constraint = new Xml(schemaPath: __DIR__.'/Fixtures/example.xsd', schemaFlags: \LIBXML_NONET);

        $this->validate($xml, $constraint);
        $this->assertNoViolation();
    }

    public function testInvalidSchemaThrowsException()
    {
        $xml = file_get_contents(__DIR__.'/Fixtures/example.xml');

        $constraint = new Xml(schemaPath: __DIR__.'/Fixtures/invalid.xsd');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The XSD schema file "%s" is not valid.', realpath(__DIR__.'/Fixtures/invalid.xsd')));

        $this->validate($xml, $constraint);
    }

    public function testTooLargePayloadRaisesViolation()
    {
        $constraint = new Xml(tooLargeMessage: 'myTooLargeMessage', maxSize: 64);

        $value = '<root>'.str_repeat('a', 80).'</root>';

        $this->validate($value, $constraint);

        $this->buildViolation('myTooLargeMessage')
            ->setParameter('{{ size }}', (string) \strlen($value))
            ->setParameter('{{ limit }}', '64')
            ->setCode(Xml::TOO_LARGE_ERROR)
            ->assertRaised();
    }

    public function testPayloadAtLimitIsValidated()
    {
        $value = '<root/>';
        $constraint = new Xml(maxSize: \strlen($value));

        $this->validate($value, $constraint);
        $this->assertNoViolation();
    }

    #[DataProvider('nonPositiveMaxSizes')]
    public function testNonPositiveMaxSizeIsRejected(int $maxSize)
    {
        $this->expectException(ConstraintDefinitionException::class);

        new Xml(maxSize: $maxSize);
    }

    public static function nonPositiveMaxSizes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }
}
