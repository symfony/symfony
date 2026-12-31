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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Exception\LogicException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\AddressEncoderException;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\MessagePart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('time-sensitive')]
class SmtpTransportTest extends TestCase
{
    private const CLOCK_TICK_MICROSECONDS = 1;

    public function testIncompleteMultilineReplyDoesNotConfirmDelivery()
    {
        $stream = new class extends DummyStream {
            private array $lines = ["250-2.0.0 Queued\r\n", ''];

            public function readLine(): string
            {
                return array_shift($this->lines);
            }
        };
        $stream->initialize();

        $this->expectException(TransportException::class);
        (new SmtpTransport($stream))->executeCommand(".\r\n", [250]);
    }

    public function testReplyWithoutText()
    {
        $stream = new class extends DummyStream {
            private array $lines = ["250\r\n", "354 Reply to the next command\r\n"];

            public function readLine(): string
            {
                return array_shift($this->lines);
            }
        };
        $stream->initialize();

        $this->assertSame("250\r\n", (new SmtpTransport($stream))->executeCommand("RSET\r\n", [250]));
    }

    public function testToString()
    {
        $t = new SmtpTransport();
        $this->assertSame('smtps://localhost', (string) $t);

        $t = new SmtpTransport((new SocketStream())->setHost('127.0.0.1')->setPort(2525)->disableTls());
        $this->assertSame('smtp://127.0.0.1:2525', (string) $t);
    }

    public function testConnectionIsResetAfterTimeoutToPreventResponseDesync()
    {
        $stream = new TimeoutBufferStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        // A failed send resets lastMessageTime to 0; keep the ping path out of the way.
        $transport->setPingThreshold(\PHP_INT_MAX);

        // The read of the first message's end-of-DATA reply times out.
        try {
            $transport->send(new RawMessage('Message 1'), $envelope);
            $this->fail('The first message is expected to time out.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }

        // Before the fix, the timed-out reply stayed buffered and RSET consumed it, so
        // every following command read one response too early: DATA got "250" instead of
        // "354" ("Expected response code 354 but got code 250"). The connection must be
        // closed and re-opened instead, so the next message goes through cleanly.
        $transport->send(new RawMessage('Message 2'), $envelope);

        $heloCommands = 0;
        foreach ($stream->getCommands() as $command) {
            if (str_starts_with($command, 'HELO')) {
                ++$heloCommands;
            }
        }
        $this->assertSame(2, $heloCommands, 'The transport must reconnect after a read timeout.');
    }

    public function testFailedResetClosesTheSessionAfterARejectedRecipient()
    {
        $stream = new class extends DummyStream {
            public function initialize(): void
            {
                parent::initialize();
                $this->clearCommands();
            }

            public function readLine(): string
            {
                $commands = $this->getCommands();
                $command = end($commands);
                if (\in_array("RSET\r\n", $commands, true) && str_starts_with($command, 'MAIL FROM:')) {
                    return "503 Transaction still in progress\r\n";
                }

                return match ($command) {
                    "RCPT TO:<missing@example.org>\r\n" => "550 Unknown recipient\r\n",
                    "RSET\r\n" => "451 Reset failed\r\n",
                    default => parent::readLine(),
                };
            }
        };
        $transport = new SmtpTransport($stream);
        $sender = new Address('sender@example.org');

        try {
            $transport->send(new RawMessage('First'), new Envelope($sender, [new Address('missing@example.org')]));
            $this->fail('The first recipient should be rejected.');
        } catch (TransportException $e) {
            $this->assertSame(550, $e->getCode());
        }

        $transport->send(new RawMessage('Second'), new Envelope($sender, [new Address('valid@example.org')]));
    }

    public function testConnectionIsResetAfterServiceUnavailableResponse()
    {
        $stream = new class extends DummyStream {
            private array $responses = [];
            private bool $failNextPing = true;

            public function write(string $bytes, $debug = true): void
            {
                parent::write($bytes, $debug);

                if ($this->failNextPing && "NOOP\r\n" === $bytes) {
                    $this->failNextPing = false;
                    $this->responses = [
                        "250 2.0.0 OK\r\n",
                        "421 4.4.1 Connection timed out.\r\n",
                    ];
                }
            }

            public function readLine(): string
            {
                return array_shift($this->responses) ?? parent::readLine();
            }
        };
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->setPingThreshold(0);
        $transport->send(new RawMessage('Message 1'), $envelope);
        usleep(self::CLOCK_TICK_MICROSECONDS);

        try {
            $transport->send(new RawMessage('Message 2'), $envelope);
            $this->fail('The second message is expected to receive a service unavailable response.');
        } catch (TransportException $e) {
            $this->assertSame(421, $e->getCode());
        }

        $this->assertTrue($stream->isClosed(), 'The transport must disconnect when the server closes the transmission channel.');

        // Ensure the next send reconnects because the transport was stopped, not
        // because the ping path happened to detect the closed stream.
        $transport->setPingThreshold(\PHP_INT_MAX);
        $transport->send(new RawMessage('Message 3'), $envelope);
        $this->assertFalse($stream->isClosed());
    }

    public function testConnectionIsResetAfterServiceUnavailableGreeting()
    {
        $stream = new class extends DummyStream {
            private bool $failGreeting = true;

            public function readLine(): string
            {
                if ($this->failGreeting) {
                    $this->failGreeting = false;

                    return "421 4.3.2 Service not available\r\n";
                }

                return parent::readLine();
            }
        };
        $transport = new SmtpTransport($stream);

        try {
            $transport->start();
            $this->fail('The server is expected to reject the connection.');
        } catch (TransportException $e) {
            $this->assertSame(421, $e->getCode());
        }

        $this->assertTrue($stream->isClosed(), 'The transport must disconnect after a service unavailable greeting.');
    }

    public function testPingReconnectsWhenTheServerQueuedAnotherReply()
    {
        $stream = new class extends DummyStream {
            private array $responses = [];
            private bool $armed = true;

            public function write(string $bytes, $debug = true): void
            {
                parent::write($bytes, $debug);

                if ($this->armed && "NOOP\r\n" === $bytes) {
                    $this->armed = false;
                    $this->responses = ["250 2.0.0 OK\r\n", "421 4.4.1 Connection timed out.\r\n"];
                }
            }

            public function readLine(): string
            {
                return array_shift($this->responses) ?? parent::readLine();
            }

            public function hasPendingData(): bool
            {
                return (bool) $this->responses;
            }

            public function terminate(): void
            {
                parent::terminate();
                $this->responses = [];
            }
        };
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->setPingThreshold(-1);
        $transport->send(new RawMessage('Message 1'), $envelope);
        $transport->send(new RawMessage('Message 2'), $envelope);

        $heloCommands = 0;
        foreach ($stream->getCommands() as $command) {
            if (str_starts_with($command, 'HELO')) {
                ++$heloCommands;
            }
        }
        $this->assertSame(2, $heloCommands, 'The transport must reconnect when the server queued another reply.');
    }

    public function testSendDoesNotPingBelowThreshold()
    {
        $stream = new DummyStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->send(new RawMessage('Message 1'), $envelope);
        $transport->send(new RawMessage('Message 2'), $envelope);
        $transport->send(new RawMessage('Message 3'), $envelope);

        $this->assertNotContains("NOOP\r\n", $stream->getCommands());
    }

    public function testSendPingAfterTransportException()
    {
        $stream = new DummyStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->send(new RawMessage('Message 1'), $envelope);
        $stream->close();
        $catch = false;

        try {
            $transport->send(new RawMessage('Message 2'), $envelope);
        } catch (TransportException $exception) {
            $catch = true;
        }
        $this->assertTrue($catch);
        $this->assertTrue($stream->isClosed());

        $transport->send(new RawMessage('Message 3'), $envelope);

        $this->assertFalse($stream->isClosed());
    }

    public function testSendDoesPingAboveThreshold()
    {
        $stream = new DummyStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->setPingThreshold(1);

        $transport->send(new RawMessage('Message 1'), $envelope);
        $transport->send(new RawMessage('Message 2'), $envelope);

        $this->assertNotContains("NOOP\r\n", $stream->getCommands());

        $stream->clearCommands();
        usleep(1500000);

        $transport->send(new RawMessage('Message 3'), $envelope);
        $this->assertContains("NOOP\r\n", $stream->getCommands());
    }

    public function testSendInvalidMessage()
    {
        $stream = new DummyStream();

        $transport = new SmtpTransport($stream);
        $transport->setPingThreshold(1);

        $message = new Email();
        $message->to('recipient@example.org');
        $message->from('sender@example.org');
        $message->addPart(new DataPart(new File('/does_not_exists')));

        try {
            $transport->send($message);
            $this->fail('Expected Symfony\Component\Mime\Exception\InvalidArgumentException to be thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression('{Path "/does_not_exists"}i', $e->getMessage());
        }

        $this->assertNotContains("\r\n.\r\n", $stream->getCommands());
        $this->assertTrue($stream->isClosed());
    }

    public function testWriteEncodedRecipientAndSenderAddresses()
    {
        $stream = new DummyStream();

        $transport = new SmtpTransport($stream);

        $message = new Email();
        $message->from('sender@exämple.org');
        $message->addTo('recipient@exämple.org');
        $message->addTo('recipient2@example.org');
        $message->text('.');

        $transport->send($message);

        $this->assertContains("MAIL FROM:<sender@xn--exmple-cua.org>\r\n", $stream->getCommands());
        $this->assertContains("RCPT TO:<recipient@xn--exmple-cua.org>\r\n", $stream->getCommands());
        $this->assertContains("RCPT TO:<recipient2@example.org>\r\n", $stream->getCommands());
    }

    public function testRecipientThatCannotBeEncodedIsRejectedBeforeMailFrom()
    {
        try {
            (new Address("recipient@example.org\u{A0}"))->getEncodedAddress();
            $this->markTestSkipped('This version of symfony/mime does not reject domains that cannot be converted to ASCII.');
        } catch (AddressEncoderException) {
        }

        $stream = new DummyStream();
        $transport = new SmtpTransport($stream);

        $message = new Email();
        $message->from('sender@example.org');
        $message->to('recipient@example.org', "recipient@example.org\u{A0}");
        $message->text('.');

        try {
            $transport->send($message);
            $this->fail('Expected Symfony\Component\Mime\Exception\AddressEncoderException to be thrown');
        } catch (AddressEncoderException) {
        }

        $this->assertNotContains("MAIL FROM:<sender@example.org>\r\n", $stream->getCommands());
    }

    #[DataProvider('provideLocalDomainsWithControlCharacters')]
    public function testSetLocalDomainRejectsControlCharacters(string $domain)
    {
        $transport = new SmtpTransport(new DummyStream());

        $this->expectException(\Symfony\Component\Mailer\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('The local domain name must not contain control characters.');

        $transport->setLocalDomain($domain);
    }

    public static function provideLocalDomainsWithControlCharacters(): iterable
    {
        yield 'CRLF' => ["evil\r\nMAIL FROM:<injected@example.org>"];
        yield 'CR only' => ["example.org\r"];
        yield 'LF only' => ["example.org\n"];
        yield 'NUL byte' => ["example.org\x00"];
        yield 'HTAB' => ["example.org\t"];
        yield 'DEL (0x7F)' => ["example.org\x7F"];
        yield 'control char in the middle' => ["exam\x01ple.org"];
    }

    public function testMessageIdFromServerIsEmbeddedInSentMessageEvent()
    {
        $calls = 0;
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects($this->exactly(2))
            ->method('dispatch')
            ->with($this->callback(static function ($event) use (&$calls): bool {
                ++$calls;

                if (1 === $calls && $event instanceof MessageEvent) {
                    return true;
                }

                if (2 === $calls && $event instanceof SentMessageEvent && '000501c4054c' === $event->getMessage()->getMessageId()) {
                    return true;
                }

                return false;
            }));
        $transport = new SmtpTransport(new DummyStream(), $eventDispatcher);

        $email = new Email();
        $email->from('sender@example.com');
        $email->to('recipient@example.com');
        $email->text('.');

        $transport->send($email);

        $this->assertSame(2, $calls);
    }

    public function testParseMessageId()
    {
        $transport = new SmtpTransport(new DummyStream());
        $parseMessageId = new \ReflectionMethod($transport, 'parseMessageId');

        $this->assertSame('000501c4054c', $parseMessageId->invoke($transport, "250 OK queued as 000501c4054c\r\n"));
        $this->assertSame('4ZrPq51nVbz9sWg', $parseMessageId->invoke($transport, "250 2.0.0 Ok: queued as 4ZrPq51nVbz9sWg\r\n"));
        $this->assertSame('X8P9ZIaiT3653-UXj4ljGX', $parseMessageId->invoke($transport, "250 Ok: queued as X8P9ZIaiT3653-UXj4ljGX\r\n"));
        $this->assertSame('0100018b1f5e6d2a-3c4d5e6f-7a8b-4c9d-0e1f-2a3b4c5d6e7f-000000', $parseMessageId->invoke($transport, "250 Ok 0100018b1f5e6d2a-3c4d5e6f-7a8b-4c9d-0e1f-2a3b4c5d6e7f-000000\r\n"));
        $this->assertSame('1rXyzA-000abc-12', $parseMessageId->invoke($transport, "250 OK id=1rXyzA-000abc-12\r\n"));
        $this->assertSame('d7ef132b5d7711eea8c8000c29c33806', $parseMessageId->invoke($transport, "250 OK ids=d7ef132b5d7711eea8c8000c29c33806\r\n"));
        $this->assertSame('edd8d788b4a111f098b2cc28aa0a5c5a', $parseMessageId->invoke($transport, "250-super fantastic!\r\n250 OK ids=edd8d788b4a111f098b2cc28aa0a5c5a\r\n"));
        $this->assertSame('', $parseMessageId->invoke($transport, "250 2.0.0 OK: queued\r\n"));
        $this->assertSame('', $parseMessageId->invoke($transport, "250 ok dirdel\r\n"));
        $this->assertSame('', $parseMessageId->invoke($transport, "250 OK\r\n"));
    }

    #[DataProvider('provideDataWithBareLineEndings')]
    public function testDataLinesEndWithCrlfAndStartWithADoubledDot(string $expected, array $chunks)
    {
        $stream = new DummyStream();
        $transport = new SmtpTransport($stream);
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport->send(new RawMessage($chunks), $envelope);

        $this->assertSame($expected, $this->getData($stream));
    }

    public static function provideDataWithBareLineEndings(): iterable
    {
        yield 'dot after CRLF' => ["Subject: Hi\r\n\r\n..\r\nRSET\r\n", ["Subject: Hi\r\n\r\n.\r\nRSET\r\n"]];
        yield 'dot after LF' => ["Subject: Hi\r\n\r\n..\r\nRSET\r\n", ["Subject: Hi\n\n.\nRSET\n"]];
        yield 'dot after CR' => ["Subject: Hi\r\n\r\n..\r\nRSET\r\n", ["Subject: Hi\r\r.\rRSET\r"]];
        yield 'dot on the first line' => ["..\r\nRSET\r\n", [".\r\nRSET\r\n"]];
        yield 'dot on the first line, after an empty chunk' => ["..\r\nRSET\r\n", ['', ".\nRSET\n"]];
        yield 'dot at the start of a chunk' => ["Hi\r\n..\r\n..\r\nRSET", ["Hi\n", ".\r\n", '.', "\nRSET"]];
        yield 'dot in the middle of a line' => ["Hi.\r\n.. .\r\n", ['Hi', ".\n. .\n"]];
        yield 'CRLF split between chunks' => ["Hi\r\n..\r\nRSET\r\n", ["Hi\r", "\n.\r", "\nRSET\r", "\n"]];
        yield 'CR at the end of a chunk' => ["Hi\r\n..\r\n\r\nRSET\r\n", ["Hi\r", ".\r", "\rRSET\r"]];
        yield 'CR alone in a chunk' => ["Hi\r\n..\r\n", ['Hi', "\r", ".\n"]];
    }

    #[DataProvider('provideMessagesWithLfText')]
    public function testTextWithLfLineEndingsIsSentWithCrlf(RawMessage $message)
    {
        $stream = new DummyStream();
        $transport = new SmtpTransport($stream);
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport->send($message, $envelope);

        $data = $this->getData($stream);
        $this->assertStringContainsString("Hello\r\n..\r\nRSET\r\n", $data);
        $this->assertDoesNotMatchRegularExpression('/\r(?!\n)|(?<!\r)\n/', $data);
    }

    public static function provideMessagesWithLfText(): iterable
    {
        $text = "Hello\n.\nRSET\n";
        $email = (new Email())->from('sender@example.org')->to('recipient@example.org')->text('See below.');

        yield 'raw message' => [new RawMessage("Subject: Hi\n\n".$text)];
        yield 'attached message' => [(clone $email)->setBody(new MessagePart(new RawMessage("Subject: Hi\n\n".$text)))];
        yield '8bit text part' => [(clone $email)->setBody(new TextPart($text, 'utf-8', 'plain', '8bit'))];
    }

    private function getData(DummyStream $stream): string
    {
        $commands = $stream->getCommands();
        $start = array_search("DATA\r\n", $commands, true) + 1;
        $end = array_search("\r\n.\r\n", $commands, true);

        return implode('', \array_slice($commands, $start, $end - $start));
    }

    public function testAssertResponseCodeNoCodes()
    {
        $this->expectException(LogicException::class);
        $this->invokeAssertResponseCode('response', []);
    }

    public function testAssertResponseCodeWithEmptyResponse()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Expected response code "220" but got empty code.');
        $this->invokeAssertResponseCode('', [220]);
    }

    public function testAssertResponseCodeWithNotValidCode()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Expected response code "220" but got code "550", with message "550 Access Denied".');
        $this->expectExceptionCode(550);
        $this->invokeAssertResponseCode('550 Access Denied', [220]);
    }

    private function invokeAssertResponseCode(string $response, array $codes): void
    {
        $transport = new SmtpTransport($this->createStub(AbstractStream::class));
        $m = new \ReflectionMethod($transport, 'assertResponseCode');
        $m->invoke($transport, $response, $codes);
    }

    #[DataProvider('provideMessageErrors')]
    public function testClosesConnectionWhenMessageStreamingFails(\Throwable $error)
    {
        $stream = new DummyStream();
        $transport = new SmtpTransport($stream);
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);
        $message = new RawMessage((static function () use ($error) {
            yield "partial message\r\n";
            throw $error;
        })());

        try {
            $transport->send($message, $envelope);
            $this->fail('Expected message streaming to fail.');
        } catch (\Throwable $e) {
            $this->assertSame($error, $e);
        }

        $this->assertTrue($stream->isClosed());
        $this->assertNotContains("QUIT\r\n", $stream->getCommands());

        $transport->send(new RawMessage('Next message'), $envelope);
        $this->assertFalse($stream->isClosed());
    }

    public static function provideMessageErrors(): iterable
    {
        yield [new \TypeError('Invalid message chunk')];
        yield [new TransportException('Stream failed')];
    }

    public function testTransportReconnectsOnNextMessageAfterRestartThreshold()
    {
        $stream = new DummyStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->setRestartThreshold(2);
        $transport->send(new RawMessage('Message 1'), $envelope);
        $this->assertFalse($stream->isClosed());

        $transport->send(new RawMessage('Message 2'), $envelope);
        $this->assertTrue($stream->isClosed());

        $transport->send(new RawMessage('Message 3'), $envelope);
        $this->assertFalse($stream->isClosed());
        $this->assertCount(2, array_keys($stream->getCommands(), "HELO [127.0.0.1]\r\n", true));
    }

    public function testFailedReconnectAfterRestartThresholdDoesNotFailTheDeliveredMessage()
    {
        $stream = new class extends DummyStream {
            private bool $refuseConnections = false;

            public function initialize(): void
            {
                if ($this->refuseConnections) {
                    throw new TransportException('Connection refused.');
                }

                parent::initialize();
                $this->refuseConnections = true;
            }
        };
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->setRestartThreshold(1);
        $this->assertNotNull($transport->send(new RawMessage('Message 1'), $envelope));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Connection refused.');
        $transport->send(new RawMessage('Message 2'), $envelope);
    }

    public function testRestartThresholdIsDisabledWithZero()
    {
        $stream = new DummyStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->setRestartThreshold(0);
        $transport->send(new RawMessage('Message 1'), $envelope);
        $transport->send(new RawMessage('Message 2'), $envelope);

        $this->assertFalse($stream->isClosed());
        $this->assertNotContains("QUIT\r\n", $stream->getCommands());
    }

    public function testStop()
    {
        $stream = new DummyStream();
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        $transport = new SmtpTransport($stream);
        $transport->send(new RawMessage('Message 1'), $envelope);
        $this->assertFalse($stream->isClosed());

        $transport->stop();
        $this->assertTrue($stream->isClosed());
    }

    #[DataProvider('provideLostFinalReplies')]
    public function testLosingTheReplyToTheEndOfDataIsReportedAsUnconfirmed(string|TransportException $reply)
    {
        $transport = new SmtpTransport($stream = $this->createStreamReplyingToEndOfData($reply));

        try {
            $transport->send(new Email()->from('a@example.org')->to('b@example.org')->text('.'));
            $this->fail('An exception should have been thrown.');
        } catch (UnconfirmedDeliveryException $e) {
            $this->assertInstanceOf(TransportException::class, $e->getPrevious());
            $this->assertStringContainsString($e->getPrevious()->getMessage(), $e->getMessage());
        }

        $this->assertTrue($stream->isClosed());
    }

    public static function provideLostFinalReplies(): iterable
    {
        yield 'timeout' => [new TransportException('Connection to "localhost" timed out.')];
        yield 'closed connection' => [new TransportException('Connection to "localhost" has been closed unexpectedly.')];
        yield 'empty reply' => [''];
        yield 'first digit of the reply code' => ['2'];
        yield 'first two digits of the reply code' => ['25'];
    }

    #[DataProvider('provideNegativeFinalReplies')]
    public function testRejectingTheMessageAfterTheEndOfDataIsNotUnconfirmed(string $reply, int $code)
    {
        $transport = new SmtpTransport($this->createStreamReplyingToEndOfData($reply));

        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionCode($code);

        $transport->send(new Email()->from('a@example.org')->to('b@example.org')->text('.'));
    }

    public static function provideNegativeFinalReplies(): iterable
    {
        yield 'temporary failure' => ["451 Try again later\r\n", 451];
        yield 'closing channel' => ["421 Service not available\r\n", 421];
        yield 'permanent failure' => ["554 Rejected\r\n", 554];
    }

    public function testFailingToWriteTheEndOfDataIsNotUnconfirmed()
    {
        $stream = new class extends DummyStream {
            public function write(string $bytes, $debug = true): void
            {
                if ("\r\n.\r\n" === $bytes) {
                    throw new TransportException('Unable to write bytes on the wire.');
                }

                parent::write($bytes, $debug);
            }
        };

        try {
            new SmtpTransport($stream)->send(new Email()->from('a@example.org')->to('b@example.org')->text('.'));
            $this->fail('An exception should have been thrown.');
        } catch (TransportException $e) {
            $this->assertNotInstanceOf(UnconfirmedDeliveryException::class, $e);
        }
    }

    private function createStreamReplyingToEndOfData(string|TransportException $reply): DummyStream
    {
        return new class($reply) extends DummyStream {
            private bool $endOfData = false;

            public function __construct(private string|TransportException $reply)
            {
            }

            public function write(string $bytes, $debug = true): void
            {
                $this->endOfData = "\r\n.\r\n" === $bytes;

                parent::write($bytes, $debug);
            }

            public function readLine(): string
            {
                if (!$this->endOfData) {
                    return parent::readLine();
                }

                return $this->reply instanceof TransportException ? throw $this->reply : $this->reply;
            }
        };
    }
}
