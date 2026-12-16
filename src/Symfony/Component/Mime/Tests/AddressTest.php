<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class AddressTest extends TestCase
{
    public function testConstructor()
    {
        $a = new Address('fabien@symfonï.com');
        $this->assertEquals('fabien@symfonï.com', $a->getAddress());
        $this->assertEquals('fabien@xn--symfon-nwa.com', $a->toString());
        $this->assertEquals('fabien@xn--symfon-nwa.com', $a->getEncodedAddress());

        $a = new Address('fabien@symfonï.com', 'Fabien');
        $this->assertEquals('Fabien', $a->getName());
        $this->assertEquals('fabien@symfonï.com', $a->getAddress());
        $this->assertEquals('"Fabien" <fabien@xn--symfon-nwa.com>', $a->toString());
        $this->assertEquals('fabien@xn--symfon-nwa.com', $a->getEncodedAddress());
    }

    public function testConstructorWithInvalidAddress()
    {
        $this->expectException(RfcComplianceException::class);
        new Address('fab   pot@symfony.com');
    }

    #[DataProvider('provideValidAddresses')]
    public function testConstructorWithValidAddress(string $address)
    {
        $this->assertSame($address, (new Address($address))->getAddress());
    }

    public static function provideValidAddresses(): iterable
    {
        yield ['user@example.com'];
        yield ['first.last+tag@mail.example.co.uk'];
        yield ['o_k-1@a-b.io'];
        yield ['0123456789abcdef0123456789abcdef@example.com'];
        yield ["o'brien@example.com"];
        yield ['user@localhost'];
        yield ['user@[127.0.0.1]'];
    }

    #[DataProvider('provideInvalidAddresses')]
    public function testConstructorWithInvalidAddresses(string $address)
    {
        $this->expectException(RfcComplianceException::class);

        new Address($address);
    }

    public static function provideInvalidAddresses(): iterable
    {
        yield ['a..b@example.com'];
        yield ['.a@example.com'];
        yield ['a.@example.com'];
        yield ['a@-example.com'];
        yield ['a@example-.com'];
        yield ['a@example..com'];
        yield ['a@.example.com'];
        yield ['a@example.com.'];
        yield ['@example.com'];
        yield ['a@'];
    }

    public function testConstructorWithUnquotedAtSignInLocalPart()
    {
        $this->expectException(RfcComplianceException::class);
        $this->expectExceptionMessage('Email "em@il@example.test" does not comply with addr-spec of RFC 5322.');
        new Address('em@il@example.test');
    }

    public function testConstructorWithQuotedAtSignInLocalPart()
    {
        $a = new Address('"em@il"@example.test');
        $this->assertSame('"em@il"@example.test', $a->getAddress());
    }

    public function testConstructorWithAtSignInDomainLiteral()
    {
        $a = new Address('user@[em@il]');
        $this->assertSame('user@[em@il]', $a->getAddress());
    }

    public function testConstructorWithUnquotedAtSignInLocalPartAndDomainLiteral()
    {
        $this->expectException(RfcComplianceException::class);
        new Address('em@il@[example]');
    }

    public function testConstructorWithQuotedAtSignInLocalPartAndDomainLiteral()
    {
        $a = new Address('"em@il"@[em@il]');
        $this->assertSame('"em@il"@[em@il]', $a->getAddress());
    }

    public function testConstructorWithAnAtSignInACommentInTheDomain()
    {
        $a = new Address('user@example(c@mment).test');
        $this->assertSame('user@example(c@mment).test', $a->getAddress());
    }

    #[DataProvider('provideAddrSpecsWithSpecials')]
    public function testConstructorWithSpecialsInQuotedStringsCommentsAndDomainLiterals(string $address)
    {
        $a = new Address($address);

        $this->assertSame($address, $a->getAddress());
    }

    public static function provideAddrSpecsWithSpecials(): iterable
    {
        yield 'quoted string' => ['"a,b:c;<d>"@example.com'];
        yield 'quoted pair' => ['"a\\"b(c"@example.com'];
        yield 'comment in the domain' => ['user@example(a,b;c).test'];
        yield 'domain-literal' => ['user@[127.0.0.1]'];
    }

    #[DataProvider('provideMoreThanOneAddrSpec')]
    public function testConstructorWithMoreThanOneAddrSpec(string $address)
    {
        $this->expectException(RfcComplianceException::class);

        new Address($address);
    }

    public static function provideMoreThanOneAddrSpec(): iterable
    {
        yield 'list after a quoted at sign' => ['"a@b"@example.com,c'];
        yield 'list in the domain' => ['a@example.com,b'];
    }

    #[DataProvider('provideAddressesWithControlCharacters')]
    public function testConstructorRejectsControlCharactersInAddress(string $address)
    {
        $this->expectException(InvalidArgumentException::class);
        new Address($address);
    }

    public static function provideAddressesWithControlCharacters(): iterable
    {
        yield 'CRLF in quoted-string' => ["\"x\r\nBcc: attacker@evil\"@example.com"];
        yield 'CR only' => ["foo\r@example.com"];
        yield 'LF only' => ["foo\n@example.com"];
        yield 'NUL byte' => ["foo\x00@example.com"];
        yield 'HTAB' => ["foo\t@example.com"];
        yield 'DEL (0x7F)' => ["foo\x7F@example.com"];
        yield 'control char in domain' => ["foo@example\x01.com"];
    }

    #[DataProvider('provideNamesWithControlCharacters')]
    public function testConstructorStripsControlCharactersFromName(string $name)
    {
        $a = new Address('fabien@symfony.com', $name);
        $this->assertSame('ab', $a->getName());
        $this->assertSame('"ab" <fabien@symfony.com>', $a->toString());
    }

    public function testConstructorKeepsTheOnlyControlCharacterLegalInAPhrase()
    {
        $a = new Address('fabien@symfony.com', "Jean\tDupont");
        $this->assertSame("Jean\tDupont", $a->getName());
    }

    public static function provideNamesWithControlCharacters(): iterable
    {
        yield 'NUL byte' => ["a\x00b"];
        yield 'SOH (0x01)' => ["a\x01b"];
        yield 'LF' => ["a\nb"];
        yield 'CR' => ["a\rb"];
        yield 'VT (0x0B)' => ["a\x0Bb"];
        yield 'US (0x1F)' => ["a\x1Fb"];
        yield 'DEL (0x7F)' => ["a\x7Fb"];
    }

    public function testCreate()
    {
        $this->assertSame($a = new Address('fabien@symfony.com'), Address::create($a));
        $this->assertSame($b = new Address('helene@symfony.com', 'Helene'), Address::create($b));
        $this->assertEquals($a, Address::create('fabien@symfony.com'));
    }

    public function testCreateWithInvalidFormat()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not parse "<fabien@symfony" to a "Symfony\Component\Mime\Address" instance.');

        Address::create('<fabien@symfony');
    }

    #[DataProvider('provideAddrSpecsWithAngleBrackets')]
    public function testCreateWithAnAddrSpecThatHoldsAngleBrackets(string $addrSpec)
    {
        $address = Address::create($addrSpec);

        $this->assertSame($addrSpec, $address->getAddress());
        $this->assertSame('', $address->getName());
    }

    public static function provideAddrSpecsWithAngleBrackets(): iterable
    {
        yield 'quoted local part' => ['"<jane@example.org>"@example.com'];
        yield 'comment in the domain' => ['jane@example(<jane@example.org>).com'];
        yield 'domain-literal' => ['jane@[<jane@example.org>]'];
    }

    #[DataProvider('provideInvalidAddrSpecsWithAngleBrackets')]
    public function testCreateWithAnInvalidAddrSpecThatHoldsAngleBrackets(string $addrSpec)
    {
        $this->expectException(RfcComplianceException::class);

        Address::create($addrSpec);
    }

    public static function provideInvalidAddrSpecsWithAngleBrackets(): iterable
    {
        yield 'quoted string followed by an atom' => ['"<jane@example.org>".jane@example.com'];
        yield 'domain after the closing angle bracket' => ['jane <jane@example.org>@example.com'];
    }

    #[DataProvider('fromStringProvider')]
    public function testCreateWithString($string, $displayName, $addrSpec)
    {
        $address = Address::create($string);
        $this->assertEquals($displayName, $address->getName());
        $this->assertEquals($addrSpec, $address->getAddress());
        $fromToStringAddress = Address::create($address->toString());
        $this->assertEquals($displayName, $fromToStringAddress->getName());
        $this->assertEquals($addrSpec, $fromToStringAddress->getAddress());
    }

    #[DataProvider('displayNameRoundTripProvider')]
    public function testCreateFromToStringKeepsTheDisplayName(string $name)
    {
        $address = new Address('fabien@symfony.com', $name);

        $this->assertSame($name, Address::create($address->toString())->getName());
    }

    public static function displayNameRoundTripProvider(): iterable
    {
        yield 'quote' => ['Fabien "Potencier'];
        yield 'backslash' => ['Fabien \\ Potencier'];
        yield 'trailing backslash' => ['Fabien\\'];
        yield 'quoted' => ['"Fabien"'];
        yield 'single quoted' => ["'Fabien'"];
        yield 'angle bracket' => ['Fabien <Potencier'];
        yield 'long' => [str_repeat('a"', 10000)];
    }

    public function testCreateWithQuotedDisplayName()
    {
        $this->assertSame('Fab"ien', Address::create('"Fab\\"ien" <fabien@symfony.com>')->getName());
        $this->assertSame('Fabien', Address::create("'Fabien' <fabien@symfony.com>")->getName());
        $this->assertSame("Fabien 'Boss'", Address::create("\"Fabien 'Boss'\" <fabien@symfony.com>")->getName());
        // only the escapes that toString() writes are removed
        $this->assertSame('ACME\\Sales', Address::create('"ACME\\Sales" <sales@example.com>')->getName());
        $this->assertSame("O\\'Brien", Address::create("\"O\\'Brien\" <obrien@example.com>")->getName());
    }

    public function testCreateWrongArg()
    {
        $this->expectException(\TypeError::class);
        Address::create(new \stdClass());
    }

    public function testCreateArray()
    {
        $fabien = new Address('fabien@symfony.com');
        $helene = new Address('helene@symfony.com', 'Helene');
        $this->assertSame([$fabien, $helene], Address::createArray([$fabien, $helene]));

        $this->assertEquals([$fabien], Address::createArray(['fabien@symfony.com']));
    }

    public function testUnicodeLocalpart()
    {
        /* dømi means example and is reserved by the .fo registry */
        $this->assertFalse((new Address('info@dømi.fo'))->hasUnicodeLocalpart());
        $this->assertTrue((new Address('dømi@dømi.fo'))->hasUnicodeLocalpart());
    }

    public function testCreateArrayWrongArg()
    {
        $this->expectException(\TypeError::class);
        Address::createArray([new \stdClass()]);
    }

    #[DataProvider('nameEmptyDataProvider')]
    public function testNameEmpty(string $name)
    {
        $mail = 'mail@example.org';
        $this->assertSame($mail, (new Address($mail, $name))->toString());
    }

    public static function nameEmptyDataProvider(): array
    {
        return [[''], [' '], [" \r\n "]];
    }

    public static function fromStringProvider()
    {
        return [
            [
                'example@example.com',
                '',
                'example@example.com',
            ],
            [
                '<example@example.com>',
                '',
                'example@example.com',
            ],
            [
                'Jane Doe <example@example.com>',
                'Jane Doe',
                'example@example.com',
            ],
            [
                'Jane Doe<example@example.com>',
                'Jane Doe',
                'example@example.com',
            ],
            [
                '\'Jane Doe\' <example@example.com>',
                'Jane Doe',
                'example@example.com',
            ],
            [
                '"Jane Doe" <example@example.com>',
                'Jane Doe',
                'example@example.com',
            ],
            [
                'Jane Doe <"ex<ample"@example.com>',
                'Jane Doe',
                '"ex<ample"@example.com',
            ],
            [
                'Jane Doe <"ex<amp>le"@example.com>',
                'Jane Doe',
                '"ex<amp>le"@example.com',
            ],
            [
                'Jane Doe > <"ex<am  p>le"@example.com>',
                'Jane Doe >',
                '"ex<am  p>le"@example.com',
            ],
            [
                'Jane Doe <example@example.com>discarded',
                'Jane Doe',
                'example@example.com',
            ],
            [
                '"example@example.com" <example@example.com>',
                'example@example.com',
                'example@example.com',
            ],
        ];
    }

    public function testEncodeNameIfNameContainsCommas()
    {
        $address = new Address('fabien@symfony.com', 'Fabien, "Potencier');
        $this->assertSame('"Fabien, \"Potencier" <fabien@symfony.com>', $address->toString());
    }

    public function testEncodeNameIfNameContainsBackslashes()
    {
        $address = new Address('fabien@symfony.com', 'Fabien \ "Potencier');
        $this->assertSame('"Fabien \\\\ \"Potencier" <fabien@symfony.com>', $address->toString());

        $address = new Address('fabien@symfony.com', 'Fabien\\');
        $this->assertSame('"Fabien\\\\" <fabien@symfony.com>', $address->toString());
    }

    public function testEncodeNameIfNameIsNotValidUtf8()
    {
        $address = new Address('fabien@symfony.com', "Fabien \xB1 \\ Potencier");
        $this->assertSame("\"Fabien \xB1 \\\\ Potencier\" <fabien@symfony.com>", $address->toString());
    }
}
