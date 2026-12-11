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
use Symfony\Component\Mailer\Exception\LogicException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Part\MessagePart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;

/**
 * @group time-sensitive
 */
class SmtpTransportTest extends TestCase
{
    public function testToString()
    {
        $t = new SmtpTransport();
        $this->assertEquals('smtps://localhost', (string) $t);

        $t = new SmtpTransport((new SocketStream())->setHost('127.0.0.1')->setPort(2525)->disableTls());
        $this->assertEquals('smtp://127.0.0.1:2525', (string) $t);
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
        $message->attachFromPath('/does_not_exists');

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

    /**
     * @dataProvider provideDataWithBareLineEndings
     */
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

    /**
     * @dataProvider provideMessagesWithLfText
     */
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
        $m->setAccessible(true);
        $m->invoke($transport, $response, $codes);
    }
}

class DummyStream extends AbstractStream
{
    /**
     * @var string
     */
    private $nextResponse;

    /**
     * @var string[]
     */
    private $commands;

    /**
     * @var bool
     */
    private $closed = true;

    public function initialize(): void
    {
        $this->closed = false;
        $this->nextResponse = '220 localhost';
    }

    public function write(string $bytes, $debug = true): void
    {
        if ($this->closed) {
            throw new TransportException('Unable to write bytes on the wire.');
        }

        $this->commands[] = $bytes;

        if (str_starts_with($bytes, 'DATA')) {
            $this->nextResponse = '354 Enter message, ending with "." on a line by itself';
        } elseif (str_starts_with($bytes, 'QUIT')) {
            $this->nextResponse = '221 Goodbye';
        } else {
            $this->nextResponse = '250 OK';
        }
    }

    public function readLine(): string
    {
        return $this->nextResponse;
    }

    public function flush(): void
    {
    }

    /**
     * @return string[]
     */
    public function getCommands(): array
    {
        return $this->commands;
    }

    public function clearCommands(): void
    {
        $this->commands = [];
    }

    protected function getReadConnectionDescription(): string
    {
        return 'null';
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function terminate(): void
    {
        parent::terminate();
        $this->closed = true;
    }
}
