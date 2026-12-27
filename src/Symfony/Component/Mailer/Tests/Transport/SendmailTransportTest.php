<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\Transport;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\DelayedEnvelope;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Tests\Transport\Smtp\DummyStream;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\ProcessStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

class SendmailTransportTest extends TestCase
{
    private const FAKE_SENDMAIL = __DIR__.'/Fixtures/fake-sendmail.php -t';
    private const FAKE_FAILING_SENDMAIL = __DIR__.'/Fixtures/fake-failing-sendmail.php -t';
    private const FAKE_INTERACTIVE_SENDMAIL = __DIR__.'/Fixtures/fake-failing-sendmail.php -bs';

    private string $argsPath;

    protected function setUp(): void
    {
        $this->argsPath = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'sf_mailer_'.hash('xxh32', __FILE__);
        putenv('SENDMAIL_ARGS_PATH='.$this->argsPath);
    }

    protected function tearDown(): void
    {
        putenv('SENDMAIL_ARGS_PATH');
        if (file_exists($this->argsPath)) {
            @unlink($this->argsPath);
        }
        unset($this->argsPath);
    }

    public function testToString()
    {
        $t = new SendmailTransport();
        $this->assertEquals('smtp://sendmail', (string) $t);
    }

    public function testToIsUsedWhenRecipientsAreNotSet()
    {
        $this->skipOnWindows();

        $mail = new Email();
        $mail
            ->from('from@mail.com')
            ->to('to@mail.com')
            ->subject('Subject')
            ->text('Some text')
        ;

        $envelope = new DelayedEnvelope($mail);

        $sendmailTransport = new SendmailTransport(self::FAKE_SENDMAIL);
        $sendmailTransport->send($mail, $envelope);

        $this->assertStringEqualsFile($this->argsPath, __DIR__.'/Fixtures/fake-sendmail.php -ffrom@mail.com -- to@mail.com');
    }

    public function testRecipientsAreUsedWhenSet()
    {
        $this->skipOnWindows();

        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = new SendmailTransport(self::FAKE_SENDMAIL);
        $sendmailTransport->send($mail, $envelope);

        $this->assertStringEqualsFile($this->argsPath, __DIR__.'/Fixtures/fake-sendmail.php -ffrom@mail.com -- recipient@mail.com');
    }

    public function testNonInteractiveProcessCanWriteOutputBeforeReadingTheMessage()
    {
        $this->skipOnWindows();

        $code = <<<'PHP'
            stream_set_blocking(STDOUT, false);
            $written = fwrite(STDOUT, str_repeat('x', 2097152));
            stream_get_contents(STDIN);
            if (2097152 !== $written) {
                exit(1);
            }
            fwrite(STDOUT, 'end of diagnostics');
            exit(42);
            PHP;
        $stream = new ProcessStream();
        $stream->setCommand(escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code));
        $stream->initialize();
        $stream->write(str_repeat('a', 2097152));
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('end of diagnostics');
        $stream->terminate();
    }

    public function testLargeStandardErrorIsFullyCaptured()
    {
        $this->skipOnWindows();

        $code = <<<'PHP'
            stream_get_contents(STDIN);
            stream_set_blocking(STDERR, false);
            for ($i = 0; $i < 256; ++$i) {
                if (8192 !== fwrite(STDERR, str_repeat('x', 8192))) {
                    exit(1);
                }
            }
            fwrite(STDERR, 'end of diagnostics');
            exit(42);
            PHP;
        $stream = new ProcessStream();
        $stream->setCommand(escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code));
        $stream->initialize();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('end of diagnostics');
        $stream->terminate();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStandardErrorIsCapturedWithoutTemporaryFile()
    {
        $this->skipOnWindows();

        eval('namespace Symfony\\Component\\Mailer\\Transport\\Smtp\\Stream; function tmpfile() { return false; }');

        $stream = new ProcessStream();
        $stream->setCommand(escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg('stream_get_contents(STDIN); fwrite(STDERR, "diagnostics"); exit(42);'));
        $stream->initialize();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Process failed with exit code 42: diagnostics');
        $stream->terminate();
    }

    public function testThrowsTransportExceptionOnFailure()
    {
        $this->skipOnWindows();

        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = new SendmailTransport(self::FAKE_FAILING_SENDMAIL);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Process failed with exit code 42: Sending failed');
        $sendmailTransport->send($mail, $envelope);
    }

    public function testStreamIsClearedOnFailure()
    {
        $this->skipOnWindows();

        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = new SendmailTransport(self::FAKE_FAILING_SENDMAIL);
        try {
            $sendmailTransport->send($mail, $envelope);
        } catch (TransportException $e) {
        }

        $streamProperty = new \ReflectionProperty(SendmailTransport::class, 'stream');
        $stream = $streamProperty->getValue($sendmailTransport);
        $innerStreamProperty = new \ReflectionProperty(ProcessStream::class, 'stream');

        $this->assertNull($innerStreamProperty->getValue($stream));
    }

    public function testDoesNotThrowWhenInteractive()
    {
        $this->skipOnWindows();

        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = new SendmailTransport(self::FAKE_INTERACTIVE_SENDMAIL);
        $transportProperty = new \ReflectionProperty(SendmailTransport::class, 'transport');

        // Replace the transport with an anonymous consumer that trigger the stream methods
        $transportProperty->setValue($sendmailTransport, new class($transportProperty->getValue($sendmailTransport)->getStream()) extends SmtpTransport {
            private $stream;

            public function __construct(ProcessStream $stream)
            {
                $this->stream = $stream;
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->stream->initialize();
                $this->stream->write('SMTP');
                $this->stream->terminate();

                return new SentMessage($message, $envelope);
            }

            public function __toString(): string
            {
                return 'Interactive mode test';
            }
        });

        $sendmailTransport->send($mail, $envelope);

        $this->assertStringEqualsFile($this->argsPath, __DIR__.'/Fixtures/fake-failing-sendmail.php -bs');
    }

    public function testStopStopsTheInteractiveTransport()
    {
        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = new SendmailTransport(self::FAKE_INTERACTIVE_SENDMAIL);
        new \ReflectionProperty(SendmailTransport::class, 'transport')->setValue($sendmailTransport, new SmtpTransport($stream = new DummyStream()));
        $sendmailTransport->send($mail, $envelope);
        $this->assertFalse($stream->isClosed());

        $sendmailTransport->stop();
        $this->assertTrue($stream->isClosed());

        $sendmailTransport->send($mail, $envelope);
        $this->assertFalse($stream->isClosed());
    }

    public function testRateLimiterAppliesToTheInteractiveTransport()
    {
        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = new SendmailTransport(self::FAKE_INTERACTIVE_SENDMAIL);
        new \ReflectionProperty(SendmailTransport::class, 'transport')->setValue($sendmailTransport, new SmtpTransport(new DummyStream()));
        $sendmailTransport->setRateLimiterFactory(new RateLimiterFactory(['id' => 'sendmail', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage()));
        $sendmailTransport->send($mail, $envelope);

        $this->expectException(RateLimitExceededException::class);
        $sendmailTransport->send($mail, $envelope);
    }

    private function skipOnWindows()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support shebangs nor non-blocking standard streams');
        }
    }

    private function defaultMailAndEnvelope(): array
    {
        $mail = new Email();
        $mail
            ->from('from@mail.com')
            ->to('to@mail.com')
            ->subject('Subject')
            ->text('Some text')
        ;

        $envelope = new DelayedEnvelope($mail);
        $envelope->setRecipients([new Address('recipient@mail.com')]);

        return [$mail, $envelope];
    }
}
