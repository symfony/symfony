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

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\Tests\Transport\Smtp\DummyStream;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

class RoundRobinTransportTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testSendNoTransports()
    {
        $this->expectException(TransportException::class);
        new RoundRobinTransport([]);
    }

    public function testToString()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('__toString')->willReturn('t1://local');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('__toString')->willReturn('t2://local');
        $t = new RoundRobinTransport([$t1, $t2]);
        $this->assertSame('roundrobin(t1://local t2://local)', (string) $t);
    }

    public function testSendAlternate()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->atLeast(1))->method('send');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->atLeast(1))->method('send');
        $t = new RoundRobinTransport([$t1, $t2]);
        $t->send(new RawMessage(''));
        $cursor = $this->assertTransports($t, -1, []);
        $t->send(new RawMessage(''));
        $cursor = $this->assertTransports($t, 0 === $cursor ? 1 : 0, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0 === $cursor ? 1 : 0, []);
    }

    public function testSendAllDead()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t = new RoundRobinTransport([$t1, $t2]);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);

        try {
            $t->send(new RawMessage(''));
        } catch (\Exception $e) {
            $this->assertInstanceOf(TransportException::class, $e);
            $this->assertStringContainsString('All transports failed.', $e->getMessage());
            $this->assertTransports($t, 0, [$t1, $t2]);

            return;
        }

        $this->fail('The expected exception was not thrown.');
    }

    public function testSendAfterAllTransportsFailed()
    {
        $rejected = new RawMessage('rejected');
        $send = static function (RawMessage $message) {
            if ('rejected' === $message->toString()) {
                throw new TransportException();
            }

            return null;
        };

        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->exactly(2))->method('send')->willReturnCallback($send);
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send')->willReturnCallback($send);
        $t = new RoundRobinTransport([$t1, $t2]);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);

        try {
            $t->send($rejected);
            $this->fail('The expected exception was not thrown.');
        } catch (TransportException $e) {
            $this->assertSame('All transports failed.', $e->getMessage());
        }

        $t->send(new RawMessage('accepted'));
        $this->assertTransports($t, 1, []);
    }

    public function testSendKeepsSkippingDeadTransportsWhenAnotherOneCanBeRetried()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->never())->method('send');
        $t = new RoundRobinTransport([$t1, $t2], 60);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 1);
        $deadTransports = new \SplObjectStorage();
        $deadTransports[$t1] = microtime(true) - 70;
        $deadTransports[$t2] = microtime(true) - 10;
        $p = new \ReflectionProperty($t, 'deadTransports');
        $p->setValue($t, $deadTransports);

        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, [$t2]);
    }

    public function testSendTriesEachTransportOnceWhenFailuresLastLongerThanTheRetryPeriod()
    {
        $fail = static function () {
            usleep(1000);
            throw new TransportException();
        };

        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')->willReturnCallback($fail);
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send')->willReturnCallback($fail);
        $t = new RoundRobinTransport([$t1, $t2], 0);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send(new RawMessage(''));
    }

    public function testSendRetriesADeadTransportWhenItsRetryPeriodEndsWhileTheOthersFail()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send');
        $deadTransports = new \SplObjectStorage();
        $deadTransports[$t2] = \INF;
        $t3 = $this->createMock(TransportInterface::class);
        $t3->expects($this->once())->method('send')->willReturnCallback(static function () use ($t2, $deadTransports) {
            // the retry period of $t2 ends
            $deadTransports[$t2] = 0.0;
            usleep(1000);
            throw new TransportException();
        });
        $t = new RoundRobinTransport([$t1, $t2, $t3], 0);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $p = new \ReflectionProperty($t, 'deadTransports');
        $p->setValue($t, $deadTransports);

        $t->send(new RawMessage(''));
        $this->assertTransports($t, 2, [$t1, $t3]);
    }

    public function testSendOneDead()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(3))->method('send');
        $t = new RoundRobinTransport([$t1, $t2]);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, [$t1]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, [$t1]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, [$t1]);
    }

    public function testSendOneDeadAndRecoveryNotWithinRetryPeriod()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->exactly(4))->method('send');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t = new RoundRobinTransport([$t1, $t2], 60);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, [$t2]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, [$t2]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, [$t2]);
    }

    public function testSendOneDeadAndRecoveryWithinRetryPeriod()
    {
        $clock = self::mockTime();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->exactly(3))->method('send');

        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(static function () {
                static $call = 0;

                if (1 === ++$call) {
                    throw new TransportException();
                }

                return null;
            });
        $t = new RoundRobinTransport([$t1, $t2], 3);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, [$t2]);
        $clock->sleep(5);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
    }

    public function testSendOneDeadMessageAlterationsDoNotPersist()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')
            ->willReturnCallback(static function (Message $message) {
                $message->getHeaders()->addTextHeader('X-Transport-1', 'value');
                throw new TransportException();
            });
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send');
        $t = new RoundRobinTransport([$t1, $t2]);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $headers = new Headers();
        $headers->addTextHeader('X-Shared', 'value');
        $message = new Message($headers);
        $t->send($message);
        $this->assertSame($message->getHeaders()->get('X-Shared')->getBody(), 'value');
        $this->assertFalse($message->getHeaders()->has('X-Transport-1'));
    }

    public function testLoggerReceivesExceptions()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->exactly(2))->method('send');

        $ex = new TransportException();
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(1))
            ->method('send')
            ->willReturnCallback(static fn () => throw $ex);
        $t2->expects($this->atLeast(1))->method('__toString')->willReturn('t2');

        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->exactly(1))
            ->method('error')
            ->with('Transport "t2" failed.', ['exception' => $ex]);

        $t = new RoundRobinTransport([$t1, $t2], logger: $log);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, [$t2]);
    }

    public function testFailureDebugInformation()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $e1 = new TransportException();
        $e1->appendDebug('Debug message 1');
        $t1->expects($this->once())->method('send')->willThrowException($e1);
        $t1->expects($this->atLeast(1))->method('__toString')->willReturn('t1');

        $t2 = $this->createMock(TransportInterface::class);
        $e2 = new TransportException();
        $e2->appendDebug('Debug message 2');
        $t2->expects($this->once())->method('send')->willThrowException($e2);
        $t2->expects($this->atLeast(1))->method('__toString')->willReturn('t2');

        $t = new RoundRobinTransport([$t1, $t2]);

        try {
            $t->send(new RawMessage(''));
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('Transport "t1": Debug message 1', $e->getDebug());
            $this->assertStringContainsString('Transport "t2": Debug message 2', $e->getDebug());

            return;
        }

        $this->fail('Expected exception was not thrown!');
    }

    public function testStopStopsTheTransportsThatHoldAConnection()
    {
        $sendmail = $this->createMock(SendmailTransport::class);
        $sendmail->expects($this->once())->method('stop');

        $transport = new RoundRobinTransport([
            new SmtpTransport($stream = new DummyStream()),
            new FailoverTransport([new SmtpTransport($nestedStream = new DummyStream())]),
            $sendmail,
            $this->createStub(TransportInterface::class),
        ]);
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('recipient@example.org')]);

        for ($i = 0; $i < 4; ++$i) {
            $transport->send(new RawMessage('Message'), $envelope);
        }
        $this->assertFalse($stream->isClosed());
        $this->assertFalse($nestedStream->isClosed());

        $transport->stop();
        $this->assertTrue($stream->isClosed());
        $this->assertTrue($nestedStream->isClosed());

        for ($i = 0; $i < 4; ++$i) {
            $transport->send(new RawMessage('Message'), $envelope);
        }
        $this->assertFalse($stream->isClosed());
        $this->assertFalse($nestedStream->isClosed());
    }

    private function assertTransports(RoundRobinTransport $transport, int $cursor, array $deadTransports)
    {
        $p = new \ReflectionProperty($transport, 'cursor');
        if (-1 !== $cursor) {
            $this->assertSame($cursor, $p->getValue($transport));
        }
        $cursor = $p->getValue($transport);

        $p = new \ReflectionProperty($transport, 'deadTransports');
        $this->assertSame($deadTransports, iterator_to_array($p->getValue($transport)));

        return $cursor;
    }

    public function testUnconfirmedDeliveryIsNotRetriedWhenDisabled()
    {
        $e = new UnconfirmedDeliveryException('Reply lost.');
        $calls = 0;
        $transports = [];
        for ($i = 0; $i < 2; ++$i) {
            $transports[$i] = $this->createStub(TransportInterface::class);
            $transports[$i]->method('send')->willReturnCallback(static function () use ($e, &$calls) {
                if (1 === ++$calls) {
                    throw $e;
                }

                return null;
            });
        }
        $transport = new RoundRobinTransport($transports, 60, new NullLogger(), false);

        try {
            $transport->send(new RawMessage('test'));
            $this->fail('An exception should have been thrown.');
        } catch (UnconfirmedDeliveryException $thrown) {
            $this->assertSame($e, $thrown);
        }

        $this->assertSame(1, $calls);

        $transport->send(new RawMessage('next'));

        $this->assertSame(2, $calls);
    }
}
