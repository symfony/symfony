<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Tests\Transport;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Teneo\Transport\TeneoSmtpTransport;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\Email;

class TeneoSmtpTransportTest extends TestCase
{
    public function testTheTransportTalksToTheRelayOverStartTls()
    {
        $transport = new TeneoSmtpTransport('USERNAME', 'PASSWORD');

        $this->assertSame('smtp://tlsrelay.teneo.be:587', (string) $transport);
        $this->assertTrue($transport->isTlsRequired());
        $this->assertSame('USERNAME', $transport->getUsername());
        $this->assertSame('PASSWORD', $transport->getPassword());
    }

    public function testTheMessageIdIsTheMessageIdHeaderWithoutAngleBrackets()
    {
        $sentMessage = $this->createTransport()->send($this->createEmail());

        $this->assertSame(1, preg_match('/^Message-ID: <([^>]++)>\r$/m', $sentMessage->toString(), $matches));
        $this->assertSame($matches[1], $sentMessage->getMessageId());
    }

    public function testATagIsSentAsTheTagHeader()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order'));

        $mime = $this->createTransport()->send($email)->toString();

        $this->assertSame(1, preg_match_all('/^X-Tag: order\r$/m', $mime));
    }

    public function testSeveralTagsAreSentAsOneHeaderJoinedByAComma()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order'));
        $email->getHeaders()->add(new TagHeader('shipping'));

        $mime = $this->createTransport()->send($email)->toString();

        $this->assertSame(1, preg_match_all('/^X-Tag: /m', $mime));
        $this->assertStringContainsString("\nX-Tag: order,shipping\r\n", $mime);
    }

    public function testATagWithACommaIsRejected()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order,shipping'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('cannot contain a comma');

        $this->createTransport()->send($email);
    }

    public function testMetadataIsSentAsOneAsciiJsonHeader()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new MetadataHeader('customer', 'c-1042'));
        $email->getHeaders()->add(new MetadataHeader('city', 'Gent/Zürich'));
        $email->getHeaders()->add(new MetadataHeader('12', '4821'));

        $mime = $this->createTransport()->send($email)->toString();

        $this->assertStringContainsString("\nX-Metadata: {\"customer\":\"c-1042\",\"city\":\"Gent/Z\\u00fcrich\",\"12\":\"4821\"}\r\n", $mime);
        $this->assertSame(1, preg_match_all('/^X-Metadata/mi', $mime), 'No X-Metadata-<key> header is left.');
    }

    public function testTagsOfMoreThanTheLimitAreRejected()
    {
        $email = $this->createEmail();
        // 141 tags of 6 bytes and 140 commas are 986 bytes, one more byte is too long
        for ($i = 0; $i < 140; ++$i) {
            $email->getHeaders()->add(new TagHeader('tag'.(100 + $i)));
        }
        $email->getHeaders()->add(new TagHeader('tag1000'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The Teneo tags take 987 bytes in the "X-Tag" header, the limit is 986 bytes.');

        $this->createTransport()->send($email);
    }

    public function testTagsOfExactlyTheLimitAreSent()
    {
        $email = $this->createEmail();
        for ($i = 0; $i < 141; ++$i) {
            $email->getHeaders()->add(new TagHeader('tag'.(100 + $i)));
        }

        $mime = $this->createTransport()->send($email)->toString();

        $this->assertSame(1, preg_match('/^X-Tag: ([^\r\n]{986})\r$/m', $mime));
    }

    public function testNonAsciiTagsCountWithTheirEncodedLength()
    {
        $email = $this->createEmail();
        // 399 bytes as a comma-separated list, but more than the limit as encoded words
        for ($i = 0; $i < 80; ++$i) {
            $email->getHeaders()->add(new TagHeader('éé'));
        }

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/^The Teneo tags take \d{4} bytes in the "X-Tag" header, the limit is 986 bytes\.$/');

        $this->createTransport()->send($email);
    }

    public function testANonAsciiTagIsSentAsAnEncodedWord()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('café'));
        $email->getHeaders()->add(new TagHeader('order'));

        $this->assertStringContainsString("X-Tag: =?utf-8?Q?caf=C3=A9=2Corder?=\r\n", $this->createTransport()->send($email)->toString());
    }

    public function testMetadataOfMoreThanTheLimitIsRejected()
    {
        $email = $this->createEmail();
        // {"key":""} is 10 bytes
        $email->getHeaders()->add(new MetadataHeader('key', str_repeat('a', 977)));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('987 bytes as JSON, the limit is 986 bytes');

        $this->createTransport()->send($email);
    }

    public function testMetadataOfExactlyTheLimitIsSent()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new MetadataHeader('key', str_repeat('a', 976)));

        $this->assertStringContainsString('X-Metadata: {"key":"', $this->createTransport()->send($email)->toString());
    }

    public function testAMessageWithoutTagsAndMetadataIsNotChanged()
    {
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader('X-Order-Id', '4821');

        $mime = $this->createTransport()->send($email)->toString();

        $this->assertStringContainsString("\nX-Order-Id: 4821\r\n", $mime);
        $this->assertStringNotContainsString('X-Tag', $mime);
        $this->assertStringNotContainsString('X-Metadata', $mime);
    }

    public function testTheSameEmailCanBeSentTwice()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order'));
        $email->getHeaders()->add(new TagHeader('shipping'));
        $email->getHeaders()->add(new MetadataHeader('customer', 'c-1042'));
        $transport = $this->createTransport();

        $first = $transport->send($email)->toString();
        $second = $transport->send($email)->toString();

        $this->assertCount(2, iterator_to_array($email->getHeaders()->all('X-Tag'), false));
        $this->assertTrue($email->getHeaders()->has('X-Metadata-customer'));
        $this->assertFalse($email->getHeaders()->has('X-Metadata'));

        foreach ([$first, $second] as $mime) {
            $this->assertSame(1, preg_match_all('/^X-Tag: order,shipping\r$/m', $mime));
            $this->assertSame(1, preg_match_all('/^X-Metadata: \{"customer":"c-1042"\}\r$/m', $mime));
        }
    }

    private function createEmail(): Email
    {
        return (new Email())->from('foo@example.com')->to('bar@example.com')->text('Test email body');
    }

    private function createTransport(): TeneoSmtpTransport
    {
        $stream = new class extends AbstractStream {
            private string $reply;

            public function initialize(): void
            {
                $this->reply = '220 tlsrelay.teneo.be ESMTP';
            }

            public function write(string $bytes, bool $debug = true): void
            {
                $this->reply = match (true) {
                    str_starts_with($bytes, 'DATA') => '354 Go ahead',
                    "\r\n.\r\n" === $bytes => '250 OK queued as 1A2B3C4D',
                    default => '250 OK',
                };
            }

            public function readLine(): string
            {
                return $this->reply."\r\n";
            }

            public function flush(): void
            {
            }

            public function isTLS(): bool
            {
                return true;
            }

            protected function getReadConnectionDescription(): string
            {
                return 'tlsrelay.teneo.be';
            }
        };
        $transport = new TeneoSmtpTransport('USERNAME', 'PASSWORD');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $stream);

        return $transport;
    }
}
