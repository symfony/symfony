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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\DelayedEnvelope;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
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
        $this->assertSame('smtp://sendmail', (string) $t);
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

    #[DataProvider('invalidTimeoutProvider')]
    public function testSetTimeoutRejectsInvalidValues(float $timeout)
    {
        $sendmailTransport = new SendmailTransport();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "timeout" option is not valid: it must be a positive number of seconds, "%s" given.', is_nan($timeout) ? 'NAN' : $timeout));

        $sendmailTransport->setTimeout($timeout);
    }

    public static function invalidTimeoutProvider(): iterable
    {
        yield [0.0];
        yield [-1.0];
        yield [\INF];
        yield [\NAN];
    }

    public function testInteractiveReadTimeout()
    {
        $this->skipOnWindows();

        $code = 'fwrite(STDOUT, "220 test\r\n"); fflush(STDOUT); sleep(15);';
        $command = 'exec '.escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code).' -- -bs';
        $sendmailTransport = (new SendmailTransport($command))->setTimeout(1.5);

        [$mail, $envelope] = $this->defaultMailAndEnvelope();
        $start = microtime(true);
        $exception = null;
        try {
            $sendmailTransport->send($mail, $envelope);
        } catch (TransportException $exception) {
        }
        $elapsed = microtime(true) - $start;

        $this->assertInstanceOf(TransportException::class, $exception);
        $this->assertStringContainsString('timed out.', $exception->getMessage());
        $this->assertStringContainsString('Connection to "process '.$command.'"', $exception->getMessage());
        $this->assertLessThan(5.0, $elapsed);
    }

    public function testInteractiveMidSessionTimeoutTerminatesWithoutHangingOrZombie()
    {
        $this->skipOnWindows();

        $pidFile = tempnam(sys_get_temp_dir(), 'sf_mailer_pid_');
        $code = <<<'PHP'
            file_put_contents($argv[1], (string) getmypid());
            if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, SIG_IGN);
            }
            fwrite(STDOUT, "220 test\r\n");
            fflush(STDOUT);
            fgets(STDIN);
            fwrite(STDOUT, "250 ok\r\n");
            fflush(STDOUT);
            fgets(STDIN);
            sleep(15);
            PHP;
        $command = 'exec '.escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($pidFile).' -bs';
        $sendmailTransport = (new SendmailTransport($command))->setTimeout(1.5);

        try {
            [$mail, $envelope] = $this->defaultMailAndEnvelope();
            $start = microtime(true);
            $exception = null;
            try {
                $sendmailTransport->send($mail, $envelope);
            } catch (TransportException $exception) {
            }
            $elapsed = microtime(true) - $start;

            $this->assertInstanceOf(TransportException::class, $exception);
            $this->assertStringContainsString('timed out.', $exception->getMessage());
            $this->assertLessThan(5.0, $elapsed);
            $this->assertProcessNotRunningOrZombie((int) file_get_contents($pidFile));
        } finally {
            @unlink($pidFile);
        }
    }

    public function testInteractiveProcessReuseSurvivesIdleLongerThanTimeout()
    {
        $this->skipOnWindows();

        $pidFile = tempnam(sys_get_temp_dir(), 'sf_mailer_pid_');
        $receivedFile = tempnam(sys_get_temp_dir(), 'sf_mailer_rcvd_');
        file_put_contents($pidFile, '');
        file_put_contents($receivedFile, '');
        $code = <<<'PHP'
            file_put_contents($argv[1], getmypid()."\n", FILE_APPEND);
            fwrite(STDOUT, "220 test\r\n");
            fflush(STDOUT);
            $inData = false;
            while (false !== $line = fgets(STDIN)) {
                if ($inData) {
                    if (".\r\n" === $line || ".\n" === $line) {
                        $inData = false;
                        file_put_contents($argv[2], "msg\n", FILE_APPEND);
                        fwrite(STDOUT, "250 ok\r\n");
                        fflush(STDOUT);
                    }
                    continue;
                }
                $upper = strtoupper(trim($line));
                if (str_starts_with($upper, 'HELO') || str_starts_with($upper, 'EHLO') || str_starts_with($upper, 'MAIL FROM') || str_starts_with($upper, 'RCPT TO') || str_starts_with($upper, 'NOOP') || str_starts_with($upper, 'RSET')) {
                    fwrite(STDOUT, "250 ok\r\n");
                } elseif ('DATA' === $upper) {
                    $inData = true;
                    fwrite(STDOUT, "354 start\r\n");
                } elseif ('QUIT' === $upper) {
                    fwrite(STDOUT, "221 bye\r\n");
                    fflush(STDOUT);
                    break;
                } else {
                    fwrite(STDOUT, "250 ok\r\n");
                }
                fflush(STDOUT);
            }
            PHP;
        $command = 'exec '.escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($pidFile).' '.escapeshellarg($receivedFile).' -bs';
        $sendmailTransport = (new SendmailTransport($command))->setTimeout(1.5);

        try {
            [$mail, $envelope] = $this->defaultMailAndEnvelope();
            $sendmailTransport->send($mail, $envelope);
            usleep(1800000);
            $sendmailTransport->send($mail, $envelope);
            $sendmailTransport->stop();

            $pids = array_filter(explode("\n", trim(file_get_contents($pidFile))), static fn (string $pid) => '' !== $pid);
            $received = array_filter(explode("\n", trim(file_get_contents($receivedFile))), static fn (string $line) => '' !== $line);
            $this->assertCount(1, $pids);
            $this->assertCount(2, $received);
        } finally {
            @unlink($pidFile);
            @unlink($receivedFile);
        }
    }

    public function testNonInteractiveTotalTimeout()
    {
        $this->skipOnWindows();

        $pidFile = tempnam(sys_get_temp_dir(), 'sf_mailer_pid_');
        $code = <<<'PHP'
            file_put_contents($argv[1], (string) getmypid());
            if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, SIG_IGN);
            }
            stream_get_contents(STDIN);
            sleep(15);
            PHP;
        $command = 'exec '.escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($pidFile).' -t';
        $sendmailTransport = (new SendmailTransport($command))->setTimeout(1.5);

        try {
            [$mail, $envelope] = $this->defaultMailAndEnvelope();
            $start = microtime(true);
            $exception = null;
            try {
                $sendmailTransport->send($mail, $envelope);
            } catch (TransportException $exception) {
            }
            $elapsed = microtime(true) - $start;

            $this->assertInstanceOf(TransportException::class, $exception);
            $this->assertStringContainsString('timed out.', $exception->getMessage());
            $this->assertLessThan(5.0, $elapsed);
            $this->assertProcessNotRunningOrZombie((int) file_get_contents($pidFile));
        } finally {
            @unlink($pidFile);
        }
    }

    public function testNonInteractiveWriteTimeout()
    {
        $this->skipOnWindows();

        $pidFile = tempnam(sys_get_temp_dir(), 'sf_mailer_pid_');
        $code = 'file_put_contents($argv[1], (string) getmypid()); sleep(15);';
        $command = 'exec '.escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg($code).' '.escapeshellarg($pidFile).' -t';
        $sendmailTransport = (new SendmailTransport($command))->setTimeout(1.5);

        try {
            [$mail, $envelope] = $this->defaultMailAndEnvelope();
            $mail->text(str_repeat('a', 2097152));
            $start = microtime(true);
            $exception = null;
            try {
                $sendmailTransport->send($mail, $envelope);
            } catch (TransportException $exception) {
            }
            $elapsed = microtime(true) - $start;

            $this->assertInstanceOf(TransportException::class, $exception);
            $this->assertStringContainsString('timed out.', $exception->getMessage());
            $this->assertLessThan(5.0, $elapsed);
            $this->assertProcessNotRunningOrZombie((int) file_get_contents($pidFile));
        } finally {
            @unlink($pidFile);
        }
    }

    public function testNonInteractiveNormalSendWithTimeout()
    {
        $this->skipOnWindows();

        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = (new SendmailTransport(self::FAKE_SENDMAIL))->setTimeout(2.0);
        $sendmailTransport->send($mail, $envelope);

        $this->assertStringEqualsFile($this->argsPath, __DIR__.'/Fixtures/fake-sendmail.php -ffrom@mail.com -- recipient@mail.com');
    }

    public function testTimeoutUnsetBehaviorUnchanged()
    {
        $this->skipOnWindows();

        [$mail, $envelope] = $this->defaultMailAndEnvelope();

        $sendmailTransport = (new SendmailTransport(self::FAKE_SENDMAIL))->setTimeout(null);
        $sendmailTransport->send($mail, $envelope);

        $this->assertStringEqualsFile($this->argsPath, __DIR__.'/Fixtures/fake-sendmail.php -ffrom@mail.com -- recipient@mail.com');
        $stream = new \ReflectionProperty(SendmailTransport::class, 'stream')->getValue($sendmailTransport);
        $this->assertNull($stream->getTimeout());
    }

    private function assertProcessNotRunningOrZombie(int $pid): void
    {
        $this->assertGreaterThan(0, $pid);
        $statPath = '/proc/'.$pid.'/stat';
        if (file_exists($statPath)) {
            $stat = (string) file_get_contents($statPath);
            $this->assertDoesNotMatchRegularExpression('/\) Z /', $stat);
            $this->fail(\sprintf('Process %d is still running.', $pid));
        }
        if (\function_exists('posix_kill')) {
            $this->assertFalse(posix_kill($pid, 0));
        }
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
