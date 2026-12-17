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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Header\MailboxHeader;

class MailboxHeaderTest extends TestCase
{
    public function testConstructor()
    {
        $header = new MailboxHeader('Sender', $address = new Address('fabien@symfony.com'));
        $this->assertEquals($address, $header->getAddress());
        $this->assertEquals($address, $header->getBody());
    }

    public function testAddress()
    {
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com'));
        $header->setBody($address = new Address('helene@symfony.com'));
        $this->assertEquals($address, $header->getAddress());
        $this->assertEquals($address, $header->getBody());
        $header->setAddress($address = new Address('thomas@symfony.com'));
        $this->assertEquals($address, $header->getAddress());
        $this->assertEquals($address, $header->getBody());
    }

    public function testgetBodyAsString()
    {
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com'));
        $this->assertEquals('fabien@symfony.com', $header->getBodyAsString());

        $header->setAddress(new Address('fabien@sïmfony.com'));
        $this->assertEquals('fabien@xn--smfony-iwa.com', $header->getBodyAsString());

        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', 'Fabien Potencier'));
        $this->assertEquals('Fabien Potencier <fabien@symfony.com>', $header->getBodyAsString());

        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', 'Fabien Potencier, "from Symfony"'));
        $this->assertEquals('"Fabien Potencier, \"from Symfony\"" <fabien@symfony.com>', $header->getBodyAsString());

        $header = new MailboxHeader('From', new Address('fabien@symfony.com', 'Fabien Potencier, \\escaped\\'));
        $this->assertEquals('"Fabien Potencier, \\\\escaped\\\\" <fabien@symfony.com>', $header->getBodyAsString());

        $name = 'P'.pack('C', 0x8F).'tencier';
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', 'Fabien '.$name));
        $header->setCharset('iso-8859-1');
        $this->assertEquals('Fabien =?'.$header->getCharset().'?Q?P=8Ftencier?= <fabien@symfony.com>', $header->getBodyAsString());
    }

    public function testZeroDisplayName()
    {
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', '0'));

        $this->assertSame('0 <fabien@symfony.com>', $header->getBodyAsString());
    }

    public function testUtf8CharsInLocalPart()
    {
        $header = new MailboxHeader('Sender', new Address('fabïen@symfony.com'));
        $this->assertSame('fabïen@symfony.com', $header->getBodyAsString());

        // name with single space
        $header = new MailboxHeader('Sender', new Address('fabïen@symfony.com', 'Fabïen Pötencier'));
        $this->assertSame('=?utf-8?Q?Fab=C3=AFen_P=C3=B6tencier?= <fabïen@symfony.com>', $header->getBodyAsString());

        // name with double spaces
        $header = new MailboxHeader('Sender', new Address('fabïen@symfony.com', 'Fabïen  Pötencier'));
        $this->assertSame('=?utf-8?Q?Fab=C3=AFen__P=C3=B6tencier?= <fabïen@symfony.com>', $header->getBodyAsString());
    }

    public function testBackslashIsEncodedInNonAsciiName()
    {
        $header = new MailboxHeader('Sender', new Address('jorg@example.com', 'Jörg CORP\schmidt'));
        $this->assertSame('=?utf-8?Q?J=C3=B6rg_CORP=5Cschmidt?= <jorg@example.com>', $header->getBodyAsString());
    }

    public function testSpacesBetweenEncodedWordsAreNotDropped()
    {
        // decoders ignore linear whitespace between two adjacent encoded words (RFC 2047 section 6.2),
        // so the whitespace must be folded into the encoded words themselves
        $header = new MailboxHeader('Sender', new Address('fabïen@symfony.com', 'Fabïen  Pötencier  Länge'));
        $this->assertSame('=?utf-8?Q?Fab=C3=AFen__P=C3=B6tencier__L=C3=A4nge?= <fabïen@symfony.com>', $header->getBodyAsString());

        $header = new MailboxHeader('Sender', new Address('fabïen@symfony.com', 'Fabïen   Pötencier'));
        $this->assertSame('=?utf-8?Q?Fab=C3=AFen___P=C3=B6tencier?= <fabïen@symfony.com>', $header->getBodyAsString());

        // whitespace adjacent to unencoded text is significant and stays out of the encoded words
        $header = new MailboxHeader('Sender', new Address('fabïen@symfony.com', 'Fabïen  Pötencier and  Länge  Grüße'));
        $this->assertSame('=?utf-8?Q?Fab=C3=AFen__P=C3=B6tencier?= and  =?utf-8?Q?L=C3=A4nge__Gr=C3=BC=C3=9Fe?= <fabïen@symfony.com>', $header->getBodyAsString());
    }

    public function testToString()
    {
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com'));
        $this->assertEquals('Sender: fabien@symfony.com', $header->toString());

        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', 'Fabien Potencier'));
        $this->assertEquals('Sender: Fabien Potencier <fabien@symfony.com>', $header->toString());
    }

    public function testLongDisplayNameThatIsNotAPhraseIsQuoted()
    {
        $name = str_repeat('a', 30).str_repeat(' ', 50000).'@';
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', $name));

        $start = microtime(true);
        $body = $header->getBodyAsString();

        $this->assertLessThan(1, microtime(true) - $start);
        $this->assertSame('"'.$name.'" <fabien@symfony.com>', $body);
    }

    public function testDisplayNameWithManyNestedCommentsIsQuoted()
    {
        $name = 'a'.str_repeat('(', 10000).str_repeat(')', 10000);
        $header = new MailboxHeader('Sender', new Address('fabien@symfony.com', $name));

        $this->assertSame('"'.$name.'" <fabien@symfony.com>', $header->getBodyAsString());
    }
}
