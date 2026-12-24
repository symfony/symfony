<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Header;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Group;
use Symfony\Component\Mime\Header\MailboxListHeader;

class MailboxListHeaderTest extends TestCase
{
    // RFC 5322, 3.6.2 for all tests

    public function testMailboxIsSetForAddress()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org')]);
        $this->assertEquals(['chris@swiftmailer.org'], $header->getAddressStrings());
    }

    public function testMailboxIsRenderedForNameAddress()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris Corbyn')]);
        $this->assertEquals(['Chris Corbyn <chris@swiftmailer.org>'], $header->getAddressStrings());
    }

    public function testZeroDisplayName()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', '0'), new Address('mark@swiftmailer.org')]);

        $this->assertSame(['0 <chris@swiftmailer.org>', 'mark@swiftmailer.org'], $header->getAddressStrings());
    }

    public function testAddressCanBeReturnedForAddress()
    {
        $header = new MailboxListHeader('From', $addresses = [new Address('chris@swiftmailer.org')]);
        $this->assertEquals($addresses, $header->getAddresses());
    }

    public function testQuotesInNameAreQuoted()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris Corbyn, "DHE"')]);
        $this->assertEquals(['"Chris Corbyn, \"DHE\"" <chris@swiftmailer.org>'], $header->getAddressStrings());
    }

    #[DataProvider('provideNamesWithQuotedParts')]
    public function testQuotedPartsOfNameAreKept(string $name, string $expected)
    {
        $header = new MailboxListHeader('From', [new Address('jane@example.com', $name)]);
        $this->assertSame([$expected.' <jane@example.com>'], $header->getAddressStrings());
    }

    public static function provideNamesWithQuotedParts(): iterable
    {
        yield 'in the middle' => ['Jane "JD" Doe', '"Jane \"JD\" Doe"'];
        yield 'at the end' => ['Restaurant "Adler"', '"Restaurant \"Adler\""'];
        yield 'at the start' => ['"Adler" Restaurant', '"\"Adler\" Restaurant"'];
        yield 'at both ends' => ['"Adler" and "Krone"', '"\"Adler\" and \"Krone\""'];
    }

    public function testFullyQuotedNameIsNotQuotedAgain()
    {
        $header = new MailboxListHeader('From', [new Address('jane@example.com', '"Doe, Jane"')]);
        $this->assertSame(['"Doe, Jane" <jane@example.com>'], $header->getAddressStrings());
    }

    public function testEscapeCharsInNameAreQuoted()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris Corbyn, \\escaped\\')]);
        $this->assertEquals(['"Chris Corbyn, \\\\escaped\\\\" <chris@swiftmailer.org>'], $header->getAddressStrings());
    }

    public function testParenthesesInNameAreQuoted()
    {
        $header = new MailboxListHeader('From', [new Address('j.doe@example.com', 'J Doe (ACME)')]);
        $this->assertEquals(['"J Doe (ACME)" <j.doe@example.com>'], $header->getAddressStrings());
    }

    public function testUtf8CharsInDomainAreIdnEncoded()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swïftmailer.org', 'Chris Corbyn')]);
        $this->assertEquals(['Chris Corbyn <chris@xn--swftmailer-78a.org>'], $header->getAddressStrings());
    }

    public function testUtf8CharsInLocalPart()
    {
        $header = new MailboxListHeader('From', [new Address('chrïs@swiftmailer.org', 'Chris Corbyn')]);
        $this->assertSame(['Chris Corbyn <chrïs@swiftmailer.org>'], $header->getAddressStrings());
    }

    public function testGetMailboxesReturnsNameValuePairs()
    {
        $header = new MailboxListHeader('From', $addresses = [new Address('chris@swiftmailer.org', 'Chris Corbyn, DHE')]);
        $this->assertEquals($addresses, $header->getAddresses());
    }

    public function testMultipleAddressesAsMailboxStrings()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org'), new Address('mark@swiftmailer.org')]);
        $this->assertEquals(['chris@swiftmailer.org', 'mark@swiftmailer.org'], $header->getAddressStrings());
    }

    public function testNameIsEncodedIfNonAscii()
    {
        $name = 'C'.pack('C', 0x8F).'rbyn';
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris '.$name)]);
        $header->setCharset('iso-8859-1');
        $addresses = $header->getAddressStrings();
        $this->assertEquals('Chris =?'.$header->getCharset().'?Q?C=8Frbyn?= <chris@swiftmailer.org>', array_shift($addresses));
    }

    public function testBackslashIsEncodedInNonAsciiName()
    {
        $header = new MailboxListHeader('To', [new Address('jorg@example.com', 'Jörg CORP\schmidt'), new Address('fabien@example.com', 'Fabïen \\')]);
        $this->assertSame(['=?utf-8?Q?J=C3=B6rg_CORP=5Cschmidt?= <jorg@example.com>', '=?utf-8?Q?Fab=C3=AFen_=5C?= <fabien@example.com>'], $header->getAddressStrings());
    }

    public function testEncodingLineLengthCalculations()
    {
        /* -- RFC 2047, 2.
        An 'encoded-word' may not be more than 75 characters long, including
        'charset', 'encoding', 'encoded-text', and delimiters.
        */

        $name = 'C'.pack('C', 0x8F).'rbyn';
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris '.$name)]);
        $header->setCharset('iso-8859-1');
        $addresses = $header->getAddressStrings();
        $this->assertEquals('Chris =?'.$header->getCharset().'?Q?C=8Frbyn?= <chris@swiftmailer.org>', array_shift($addresses));
    }

    public function testGetValueReturnsMailboxStringValue()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris Corbyn')]);
        $this->assertEquals('Chris Corbyn <chris@swiftmailer.org>', $header->getBodyAsString());
    }

    public function testGetValueReturnsMailboxStringValueForMultipleMailboxes()
    {
        $header = new MailboxListHeader('From', [new Address('chris@swiftmailer.org', 'Chris Corbyn'), new Address('mark@swiftmailer.org', 'Mark Corbyn')]);
        $this->assertEquals('Chris Corbyn <chris@swiftmailer.org>, Mark Corbyn <mark@swiftmailer.org>', $header->getBodyAsString());
    }

    public function testSetBody()
    {
        $header = new MailboxListHeader('From', []);
        $header->setBody($addresses = [new Address('chris@swiftmailer.org')]);
        $this->assertEquals($addresses, $header->getAddresses());
    }

    public function testGetBody()
    {
        $header = new MailboxListHeader('From', $addresses = [new Address('chris@swiftmailer.org')]);
        $this->assertEquals($addresses, $header->getBody());
    }

    public function testToString()
    {
        $header = new MailboxListHeader('From', [new Address('chris@example.org', 'Chris Corbyn'), new Address('mark@example.org', 'Mark Corbyn')]);
        $this->assertEquals('From: Chris Corbyn <chris@example.org>, Mark Corbyn <mark@example.org>', $header->toString());
    }

    public function testToStringNeverEmitsControlCharactersFromTheName()
    {
        $header = new MailboxListHeader('To', [new Address('chris@example.org', "Chris\x00Corbyn")]);
        $this->assertEquals('To: ChrisCorbyn <chris@example.org>', $header->toString());
    }

    public function testToStringWithAGroup()
    {
        $header = new MailboxListHeader('To', [new Group('Friends', [new Address('chris@example.org'), new Address('mark@example.org', 'Mark Corbyn')])]);
        $this->assertEquals('To: Friends: chris@example.org, Mark Corbyn <mark@example.org>;', $header->toString());
    }

    public function testToStringWithAnEmptyGroup()
    {
        $header = new MailboxListHeader('To', [new Group('undisclosed-recipients')]);
        $this->assertEquals('To: undisclosed-recipients:;', $header->toString());
    }

    public function testToStringWithAGroupAndAMailbox()
    {
        $header = new MailboxListHeader('To', [new Address('chris@example.org'), new Group('Friends', [new Address('mark@example.org')])]);
        $this->assertEquals('To: chris@example.org, Friends: mark@example.org;', $header->toString());
    }

    public function testGroupNameIsEncodedIfNonAscii()
    {
        $header = new MailboxListHeader('To', [new Group('Câlins', [new Address('chris@example.org')])]);
        $this->assertEquals('To: =?utf-8?Q?C=C3=A2lins?=: chris@example.org;', $header->toString());
    }

    public function testGroupNameIsQuotedIfItHasSpecials()
    {
        $header = new MailboxListHeader('To', [new Group('a:b;c', [new Address('chris@example.org')])]);
        $this->assertEquals('To: "a:b;c": chris@example.org;', $header->toString());
    }

    public function testGetAddressesFlattensGroups()
    {
        $chris = new Address('chris@example.org');
        $mark = new Address('mark@example.org');
        $header = new MailboxListHeader('To', [$chris, $friends = new Group('Friends', [$mark]), $undisclosed = new Group('undisclosed-recipients')]);

        $this->assertSame([$chris, $mark], $header->getAddresses());
        $this->assertSame([$chris, $mark], $header->getBody());
        $this->assertSame([$chris, $friends, $undisclosed], $header->getAddressList());
    }

    public function testCreateAddressList()
    {
        $list = MailboxListHeader::createAddressList(['chris@example.org', $mark = new Address('mark@example.org'), $friends = new Group('Friends')]);

        $this->assertEquals([new Address('chris@example.org'), $mark, $friends], $list);
    }

    public function testAddAddressAcceptsAGroup()
    {
        $header = new MailboxListHeader('To', []);
        $header->addAddress($chris = new Address('chris@example.org'));
        $header->addAddress($group = new Group('Friends', [new Address('mark@example.org')]));

        $this->assertSame([$chris, $group], $header->getAddressList());
    }
}
