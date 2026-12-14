<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\Transport\Smtp;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\Auth\CramMd5Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RuntimeException;
use Symfony\Component\Mime\RawMessage;

class EsmtpTransportTest extends TestCase
{
    public function testToString()
    {
        $t = new EsmtpTransport();
        $this->assertEquals('smtp://localhost', (string) $t);

        $t = new EsmtpTransport('example.com');
        if (\defined('OPENSSL_VERSION_NUMBER')) {
            $this->assertEquals('smtps://example.com', (string) $t);
        } else {
            $this->assertEquals('smtp://example.com', (string) $t);
        }

        $t = new EsmtpTransport('example.com', 2525);
        $this->assertEquals('smtp://example.com:2525', (string) $t);

        $t = new EsmtpTransport('example.com', 0, true);
        $this->assertEquals('smtps://example.com', (string) $t);

        $t = new EsmtpTransport('example.com', 0, false);
        $this->assertEquals('smtp://example.com', (string) $t);

        $t = new EsmtpTransport('example.com', 466, true);
        $this->assertEquals('smtps://example.com:466', (string) $t);
    }

    public function testExtensibility()
    {
        $stream = new DummyStream();
        $transport = new CustomEsmtpTransport('localhost', 0, null, null, null, $stream);

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        $transport->send($message);

        $this->assertContains("MAIL FROM:<sender@example.org> RET=HDRS\r\n", $stream->getCommands());
        $this->assertContains("RCPT TO:<recipient@example.org> NOTIFY=FAILURE\r\n", $stream->getCommands());
    }

    public function testSmtpUtf8()
    {
        $stream = new DummyStream();
        $transport = new SmtpUtf8EsmtpTransport('localhost', 0, null, null, null, $stream);

        $message = new Email();
        $message->from('info@dømi.fo');
        $message->addTo('dømi@dømi.fo');
        $message->text('.');

        $transport->send($message);

        $this->assertContains("MAIL FROM:<info@xn--dmi-0na.fo> SMTPUTF8\r\n", $stream->getCommands());
        $this->assertContains("RCPT TO:<dømi@xn--dmi-0na.fo>\r\n", $stream->getCommands());
    }

    public function testMissingSmtpUtf8()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);

        $message = new Email();
        $message->from('info@dømi.fo');
        $message->addTo('dømi@dømi.fo');
        $message->text('.');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The SMTP server does not support the SMTPUTF8 extension required to send to addresses with non-ASCII characters in their local-part.');
        $transport->send($message);
    }

    public function testMissingSmtpUtf8WhenServerRejectsEhlo()
    {
        $stream = new DummyStream();
        $transport = new HeloOnlyEsmtpTransport('localhost', 0, null, null, null, $stream);

        $message = new Email();
        $message->from('info@dømi.fo');
        $message->addTo('dømi@dømi.fo');
        $message->text('.');

        $this->expectException(InvalidArgumentException::class);
        $transport->send($message);
    }

    public function testCapabilitiesAreResetWhenServerRejectsEhloOnReconnect()
    {
        $stream = new DummyStream();
        $transport = new SmtpUtf8ThenHeloOnlyEsmtpTransport('localhost', 0, null, null, null, $stream);

        $message = new Email();
        $message->from('info@dømi.fo');
        $message->addTo('dømi@dømi.fo');
        $message->text('.');

        $transport->send($message);
        $this->assertContains("MAIL FROM:<info@xn--dmi-0na.fo> SMTPUTF8\r\n", $stream->getCommands());

        $transport->stop();
        $transport->rejectEhlo = true;
        $stream->clearCommands();

        try {
            $transport->send($message);
            $this->fail('An InvalidArgumentException should have been thrown.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(["HELO [127.0.0.1]\r\n"], $stream->getCommands());
    }

    public function testSmtpUtf8FallbackToIDN()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);

        $message = new Email();
        $message->from('info@dømi.fo'); // UTF8 only in the domain
        $message->addTo('example@example.com');
        $message->text('.');

        $transport->send($message);

        $this->assertContains("MAIL FROM:<info@xn--dmi-0na.fo>\r\n", $stream->getCommands());
        $this->assertContains("RCPT TO:<example@example.com>\r\n", $stream->getCommands());
    }

    public function testSize()
    {
        $stream = new DummyStream();
        $transport = new SizeEsmtpTransport('localhost', 0, null, null, null, $stream);

        $transport->send($this->createSizeTestEmail());

        $commands = $stream->getCommands();
        $dataStart = array_search("DATA\r\n", $commands, true) + 1;
        $data = implode('', \array_slice($commands, $dataStart, array_search("\r\n.\r\n", $commands, true) - $dataStart));

        $this->assertContains(\sprintf("MAIL FROM:<sender@example.org> SIZE=%d\r\n", \strlen($data)), $commands);
    }

    public function testSizeDoesNotCountDotStuffing()
    {
        $stream = new DummyStream();
        $transport = new SizeEsmtpTransport('localhost', 0, null, null, null, $stream);

        $transport->send($this->createSizeTestEmail()->text("Hello\r\n.dot\r\n..two dots\r\n."));

        $commands = $stream->getCommands();
        $dataStart = array_search("DATA\r\n", $commands, true) + 1;
        $data = implode('', \array_slice($commands, $dataStart, array_search("\r\n.\r\n", $commands, true) - $dataStart));

        $this->assertStringContainsString("\r\n...two dots", $data);
        $this->assertContains(\sprintf("MAIL FROM:<sender@example.org> SIZE=%d\r\n", \strlen(str_replace("\r\n..", "\r\n.", $data))), $commands);
    }

    public function testSizeDoesNotTurnMessageErrorsIntoTransportErrors()
    {
        $transport = new SizeEsmtpTransport('localhost', 0, null, null, null, new DummyStream());
        $message = new RawMessage((static function () {
            yield "Subject: Hello\r\n\r\n";
            throw new RuntimeException('Unable to render the message.');
        })());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to render the message.');

        $transport->send($message, new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]));
    }

    public function testSizeIsNotSentWhenNotSupported()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);

        $transport->send($this->createSizeTestEmail());

        $this->assertContains("MAIL FROM:<sender@example.org>\r\n", $stream->getCommands());
    }

    public function testSizeIsNotSentAfterHeloFallback()
    {
        $stream = new DummyStream();
        $transport = new HeloOnlyEsmtpTransport('localhost', 0, null, null, null, $stream);

        $transport->send($this->createSizeTestEmail());

        $this->assertContains("MAIL FROM:<sender@example.org>\r\n", $stream->getCommands());
    }

    public function testConstructorWithDefaultAuthenticators()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setUsername('testuser');
        $transport->setPassword('p4ssw0rd');

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('Symfony\Component\Mailer\Exception\TransportException to be thrown');
        } catch (TransportException $e) {
            $this->assertStringStartsWith('Failed to authenticate on SMTP server with username "testuser" using the following authenticators: "CRAM-MD5", "PLAIN", "LOGIN", "XOAUTH2".', $e->getMessage());
        }

        $this->assertEquals(
            [
                "EHLO [127.0.0.1]\r\n",
                // S: 250 localhost
                // S: 250-AUTH PLAIN LOGIN CRAM-MD5 XOAUTH2
                "AUTH CRAM-MD5\r\n",
                // S: 334 PDAxMjM0NTY3ODkuMDEyMzQ1NjdAc3ltZm9ueT4=
                "dGVzdHVzZXIgNTdlYzg2ODM5OWZhZThjY2M5OWFhZGVjZjhiZTAwNmY=\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
                "AUTH PLAIN dGVzdHVzZXIAdGVzdHVzZXIAcDRzc3cwcmQ=\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
                "AUTH LOGIN\r\n",
                // S: 334 VXNlcm5hbWU6
                "dGVzdHVzZXI=\r\n",
                // S: 334 UGFzc3dvcmQ6
                "cDRzc3cwcmQ=\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
                "AUTH XOAUTH2 dXNlcj10ZXN0dXNlcgFhdXRoPUJlYXJlciBwNHNzdzByZAEB\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
            ],
            $stream->getCommands()
        );
    }

    public function testConstructorWithRedefinedAuthenticators()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport(
            stream: $stream,
            authenticators: [new CramMd5Authenticator(), new LoginAuthenticator()]
        );
        $transport->setUsername('testuser');
        $transport->setPassword('p4ssw0rd');

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('Symfony\Component\Mailer\Exception\TransportException to be thrown');
        } catch (TransportException $e) {
            $this->assertStringStartsWith('Failed to authenticate on SMTP server with username "testuser" using the following authenticators: "CRAM-MD5", "LOGIN".', $e->getMessage());
        }

        $this->assertEquals(
            [
                "EHLO [127.0.0.1]\r\n",
                // S: 250 localhost
                // S: 250-AUTH PLAIN LOGIN CRAM-MD5 XOAUTH2
                "AUTH CRAM-MD5\r\n",
                // S: 334 PDAxMjM0NTY3ODkuMDEyMzQ1NjdAc3ltZm9ueT4=
                "dGVzdHVzZXIgNTdlYzg2ODM5OWZhZThjY2M5OWFhZGVjZjhiZTAwNmY=\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
                "AUTH LOGIN\r\n",
                // S: 334 VXNlcm5hbWU6
                "dGVzdHVzZXI=\r\n",
                // S: 334 UGFzc3dvcmQ6
                "cDRzc3cwcmQ=\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
            ],
            $stream->getCommands()
        );
    }

    public function testSetAuthenticators()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setUsername('testuser');
        $transport->setPassword('p4ssw0rd');
        $transport->setAuthenticators([new XOAuth2Authenticator()]);

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('Symfony\Component\Mailer\Exception\TransportException to be thrown');
        } catch (TransportException $e) {
            $this->assertStringStartsWith('Failed to authenticate on SMTP server with username "testuser" using the following authenticators: "XOAUTH2".', $e->getMessage());
        }

        $this->assertEquals(
            [
                "EHLO [127.0.0.1]\r\n",
                // S: 250 localhost
                // S: 250-AUTH PLAIN LOGIN CRAM-MD5 XOAUTH2
                "AUTH XOAUTH2 dXNlcj10ZXN0dXNlcgFhdXRoPUJlYXJlciBwNHNzdzByZAEB\r\n",
                // S: 535 5.7.139 Authentication unsuccessful
                "RSET\r\n",
                // S: 250 2.0.0 Resetting
            ],
            $stream->getCommands()
        );
    }

    public function testConstructorWithEmptyAuthenticator()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setUsername('testuser');
        $transport->setPassword('p4ssw0rd');
        $transport->setAuthenticators([]); // if no authenticators defined, then there needs to be a TransportException

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('Symfony\Component\Mailer\Exception\TransportException to be thrown');
        } catch (TransportException $e) {
            $this->assertStringStartsWith('Failed to find an authenticator supported by the SMTP server, which currently supports: "plain", "login", "cram-md5", "xoauth2".', $e->getMessage());
            $this->assertEquals(504, $e->getCode());
        }
    }

    public function testSocketTimeout()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setUsername('testuser');
        $transport->setPassword('timedout');
        $transport->setAuthenticators([new LoginAuthenticator()]);

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('Symfony\Component\Mailer\Exception\TransportException to be thrown');
        } catch (TransportException $e) {
            $this->assertStringStartsWith('Connection to "localhost" timed out.', $e->getMessage());
        }

        $this->assertEquals(
            [
                "EHLO [127.0.0.1]\r\n",
                // S: 250 localhost
                // S: 250-AUTH PLAIN LOGIN CRAM-MD5 XOAUTH2
                "AUTH LOGIN\r\n",
                // S: 334 VXNlcm5hbWU6
                "dGVzdHVzZXI=\r\n",
                // S: 334 UGFzc3dvcmQ6
                "dGltZWRvdXQ=\r\n",
            ],
            $stream->getCommands()
        );
    }

    public function testRequireTls()
    {
        $stream = new DummyStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setRequireTls(true);

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('TLS required but neither TLS or STARTTLS are in use.');

        $transport->send($message);
    }

    public function testRequireTlsWhenServerRejectsEhlo()
    {
        $stream = new DummyStream();
        $transport = new HeloOnlyEsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setRequireTls(true);

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame('TLS required but neither TLS or STARTTLS are in use.', $e->getMessage());
        }

        $this->assertSame([], $stream->getCommands());
    }

    public function testStartTlsFailsWhenTheServerSendsDataBeforeTheHandshake()
    {
        $stream = new PendingDataAfterStartTlsStream();
        $transport = new EsmtpTransport('localhost', 0, null, null, null, $stream);
        $transport->setRequireTls(true);

        $message = new Email();
        $message->from('sender@example.org');
        $message->addTo('recipient@example.org');
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Unable to connect with STARTTLS: the server sent unexpected data before the TLS handshake.', $e->getMessage());
        }

        $this->assertFalse($stream->tlsStarted);
        $this->assertSame(["EHLO [127.0.0.1]\r\n", "STARTTLS\r\n"], $stream->getCommands());
    }

    private function createSizeTestEmail(): Email
    {
        return (new Email())
            ->from('sender@example.org')
            ->to('recipient@example.org')
            ->text('Hello');
    }
}

class PendingDataAfterStartTlsStream extends DummyStream
{
    public bool $tlsStarted = false;
    private array $responses = [];
    private bool $pendingData = false;

    public function write(string $bytes, $debug = true): void
    {
        parent::write($bytes, $debug);

        $this->responses = match (true) {
            str_starts_with($bytes, 'EHLO') => ["250-localhost\r\n", "250 STARTTLS\r\n"],
            str_starts_with($bytes, 'STARTTLS') => ["220 2.0.0 Ready to start TLS\r\n"],
            default => [],
        };
        $this->pendingData = str_starts_with($bytes, 'STARTTLS');
    }

    public function readLine(): string
    {
        return array_shift($this->responses) ?? parent::readLine();
    }

    public function hasPendingData(): bool
    {
        return $this->pendingData;
    }

    public function startTLS(): bool
    {
        return $this->tlsStarted = true;
    }
}

class HeloOnlyEsmtpTransport extends EsmtpTransport
{
    public function executeCommand(string $command, array $codes): string
    {
        if (str_starts_with($command, 'EHLO ')) {
            throw new UnexpectedResponseException('Expected response code "250" but got code "502", with message "502 5.5.2 Command not implemented".', 502);
        }

        return parent::executeCommand($command, $codes);
    }
}

class SmtpUtf8ThenHeloOnlyEsmtpTransport extends EsmtpTransport
{
    public bool $rejectEhlo = false;

    public function executeCommand(string $command, array $codes): string
    {
        if (!str_starts_with($command, 'EHLO ')) {
            return parent::executeCommand($command, $codes);
        }

        if ($this->rejectEhlo) {
            throw new UnexpectedResponseException('Expected response code "250" but got code "502", with message "502 5.5.2 Command not implemented".', 502);
        }

        return parent::executeCommand($command, $codes)."250 SMTPUTF8\r\n";
    }
}

class CustomEsmtpTransport extends EsmtpTransport
{
    public function executeCommand(string $command, array $codes): string
    {
        $command = match (true) {
            str_starts_with($command, 'MAIL FROM:') && isset($this->getCapabilities()['DSN']) => substr_replace($command, ' RET=HDRS', -2, 0),
            str_starts_with($command, 'RCPT TO:') && isset($this->getCapabilities()['DSN']) => substr_replace($command, ' NOTIFY=FAILURE', -2, 0),
            default => $command,
        };

        $response = parent::executeCommand($command, $codes);

        if (str_starts_with($command, 'EHLO ')) {
            $response .= "250 DSN\r\n";
        }

        return $response;
    }
}

class SmtpUtf8EsmtpTransport extends EsmtpTransport
{
    public function executeCommand(string $command, array $codes): string
    {
        $response = parent::executeCommand($command, $codes);

        if (str_starts_with($command, 'EHLO ')) {
            $response .= "250 SMTPUTF8\r\n";
        }

        return $response;
    }
}

class SizeEsmtpTransport extends EsmtpTransport
{
    public function executeCommand(string $command, array $codes): string
    {
        $response = parent::executeCommand($command, $codes);

        if (str_starts_with($command, 'EHLO ')) {
            $response .= "250 SIZE 10240000\r\n";
        }

        return $response;
    }
}
