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
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class FailoverTransportTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testSendNoTransports()
    {
        $this->expectException(TransportException::class);
        new FailoverTransport([]);
    }

    public function testToString()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('__toString')->willReturn('t1://local');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('__toString')->willReturn('t2://local');
        $t = new FailoverTransport([$t1, $t2]);
        $this->assertSame('failover(t1://local t2://local)', (string) $t);
    }

    public function testFailoverAfterFilteringTransports()
    {
        $first = $this->createStub(TransportInterface::class);
        $first->method('send')->willThrowException(new TransportException('Unavailable'));
        $backup = $this->createMock(TransportInterface::class);
        $backup->expects($this->once())->method('send');

        $transport = new FailoverTransport([0 => $first, 2 => $backup]);
        $transport->send(new RawMessage('test'));
    }

    public function testSendFirstWork()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->exactly(3))->method('send');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->never())->method('send');
        $t = new FailoverTransport([$t1, $t2]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 1, []);
    }

    public function testFailoverReplaysNonSeekableEmailBodies()
    {
        $message = (new Email())->from('a@example.com')->to('b@example.com')->text(popen('echo content', 'r'));
        $first = $this->createMock(TransportInterface::class);
        $first->expects($this->once())->method('send')->willReturnCallback(static function (Email $email) {
            $email->toString();

            throw new TransportException();
        });
        $second = $this->createMock(TransportInterface::class);
        $second->expects($this->once())->method('send')->willReturnCallback(function (Email $email) {
            $this->assertStringContainsString('content', $email->toString());
        });

        (new FailoverTransport([$first, $second]))->send($message);
    }

    public function testSendAllDead()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t = new FailoverTransport([$t1, $t2]);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('All transports failed.');

        try {
            $t->send(new RawMessage(''));
        } finally {
            $this->assertTransports($t, 0, [$t1, $t2]);
        }
    }

    public function testFailoverReplaysAGeneratorAfterTheFirstTransportReadsIt()
    {
        $message = new RawMessage((static function () {
            yield 'some ';
            yield 'content';
        })());
        $first = $this->createMock(TransportInterface::class);
        $first->expects($this->once())->method('send')->willReturnCallback(static function (RawMessage $message) {
            self::assertSame('some content', implode('', iterator_to_array($message->toIterable(), false)));

            throw new TransportException('Delivery failed.');
        });
        $second = $this->createMock(TransportInterface::class);
        $second->expects($this->once())->method('send')->willReturnCallback(static function (RawMessage $message) {
            self::assertSame('some content', $message->toString());

            return null;
        });

        (new FailoverTransport([$first, $second]))->send($message);
    }

    public function testFailoverReplaysRawMessageFromPipe()
    {
        $message = new RawMessage(popen('echo content', 'r'));
        $first = $this->createMock(TransportInterface::class);
        $first->expects($this->once())->method('send')->willReturnCallback(static function (RawMessage $message) {
            self::assertSame('content', trim($message->toString()));

            throw new TransportException();
        });
        $second = $this->createMock(TransportInterface::class);
        $second->expects($this->once())->method('send')->willReturnCallback(static function (RawMessage $message) {
            self::assertSame('content', trim($message->toString()));

            return null;
        });

        (new FailoverTransport([$first, $second]))->send($message);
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
        $t = new FailoverTransport([$t1, $t2]);

        try {
            $t->send($rejected);
            $this->fail('The expected exception was not thrown.');
        } catch (TransportException $e) {
            $this->assertSame('All transports failed.', $e->getMessage());
        }

        $t->send(new RawMessage('accepted'));
        $this->assertTransports($t, 1, []);
    }

    public function testNestedRecoveryDoesNotRetryTheOuterMessage()
    {
        $failure = new TransportException('Unavailable');
        $first = $this->createMock(TransportInterface::class);
        $second = $this->createMock(TransportInterface::class);
        $transport = new FailoverTransport([$first, $second], 1);
        $first->expects($this->exactly(2))->method('send')->willReturnCallback(static function (RawMessage $message) use ($failure) {
            static $failed = false;
            if ($failed) {
                return null;
            }

            $failed = true;
            throw $failure;
        });
        $second->expects($this->exactly(2))->method('send')->willReturnCallback(static function () use ($transport, $failure) {
            static $nested = false;
            if (!$nested) {
                $nested = true;
                sleep(2);
                $transport->send(new RawMessage('nested'));
            }

            throw $failure;
        });

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('All transports failed.');
        $transport->send(new RawMessage('outer'));
    }

    public function testNestedSendDoesNotRestartFailoverForTheOuterMessage()
    {
        $failure = new TransportException('Unavailable');
        $first = $this->createMock(TransportInterface::class);
        $second = $this->createMock(TransportInterface::class);
        $transport = new FailoverTransport([$first, $second], 1);
        $first->expects($this->once())->method('send')->willThrowException($failure);
        $second->expects($this->exactly(2))->method('send')->willReturnCallback(static function (RawMessage $message) use ($transport, $failure) {
            static $nested = false;
            if ($nested) {
                return null;
            }

            $nested = true;
            $transport->send(new RawMessage('nested'));
            sleep(2);

            throw $failure;
        });

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('All transports failed.');
        $transport->send(new RawMessage('outer'));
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
        $t = new FailoverTransport([$t1, $t2], 0);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send(new RawMessage(''));
    }

    public function testSendOneDead()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('send')->willThrowException(new TransportException());
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(3))->method('send');
        $t = new FailoverTransport([$t1, $t2]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, [$t1]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, [$t1]);
        $t->send(new RawMessage(''));
        $this->assertTransports($t, 0, [$t1]);
    }

    public function testSendOneDeadAndRecoveryWithinRetryPeriod()
    {
        $clock = self::mockTime();

        $t1 = $this->createStub(TransportInterface::class);

        $t1
            ->method('send')
            ->willReturnCallback(static function () {
                static $call = 0;

                if (1 === ++$call) {
                    throw new TransportException();
                }

                return null;
            });

        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(4))
            ->method('send')
            ->willReturnCallback(static function () {
                static $call = 0;

                if (4 === ++$call) {
                    throw new TransportException();
                }

                return null;
            });

        $t = new FailoverTransport([$t1, $t2], 6);
        $t->send(new RawMessage('')); // t1>fail - t2>sent
        $this->assertTransports($t, 0, [$t1]);
        $clock->sleep(4);
        $t->send(new RawMessage('')); // t2>sent
        $this->assertTransports($t, 0, [$t1]);
        $clock->sleep(4);
        $t->send(new RawMessage('')); // t2>sent
        $this->assertTransports($t, 0, [$t1]);
        $clock->sleep(4);
        $t->send(new RawMessage('')); // t2>fail - t1>sent
        $this->assertTransports($t, 1, [$t2]);
        $clock->sleep(4);
        $t->send(new RawMessage('')); // t1>sent
        $this->assertTransports($t, 1, [$t2]);
    }

    public function testSendAllDeadWithinRetryPeriod()
    {
        $clock = self::mockTime();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('send')->willThrowException(new TransportException());
        $t1->expects($this->once())->method('send');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(static function () {
                static $call = 0;

                if (3 === ++$call) {
                    throw new TransportException();
                }

                return null;
            });
        $t = new FailoverTransport([$t1, $t2], 40);
        $t->send(new RawMessage(''));
        $clock->sleep(4);
        $t->send(new RawMessage(''));
        $clock->sleep(4);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('All transports failed.');
        $t->send(new RawMessage(''));
    }

    public function testSendOneDeadButRecover()
    {
        $clock = self::mockTime();

        $t1 = $this->createStub(TransportInterface::class);
        $t1->method('send')->willReturnCallback(static function () {
            static $call = 0;

            if (1 === ++$call) {
                throw new TransportException();
            }

            return null;
        });

        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(static function () {
                static $call = 0;

                if (3 === ++$call) {
                    throw new TransportException();
                }

                return null;
            });
        $t = new FailoverTransport([$t1, $t2], 1);
        $t->send(new RawMessage(''));
        $clock->sleep(1);
        $t->send(new RawMessage(''));
        $clock->sleep(1);
        $t->send(new RawMessage(''));
    }

    private function assertTransports(RoundRobinTransport $transport, int $cursor, array $deadTransports)
    {
        $p = new \ReflectionProperty(RoundRobinTransport::class, 'cursor');
        $this->assertSame($cursor, $p->getValue($transport));

        $p = new \ReflectionProperty(RoundRobinTransport::class, 'deadTransports');
        $this->assertSame($deadTransports, iterator_to_array($p->getValue($transport)));
    }

    public function testSendTriesTheNextTransportAfterAnUnconfirmedDeliveryByDefault()
    {
        $first = $this->createStub(TransportInterface::class);
        $first->method('send')->willThrowException(new UnconfirmedDeliveryException('Reply lost.'));
        $backup = $this->createMock(TransportInterface::class);
        $backup->expects($this->once())->method('send');

        new FailoverTransport([$first, $backup])->send(new RawMessage('test'));
    }

    public function testUnconfirmedDeliveryOfANestedTransportIsNotRetried()
    {
        $e = new UnconfirmedDeliveryException('Reply lost.');
        $first = $this->createStub(TransportInterface::class);
        $first->method('send')->willThrowException($e);
        $backup = $this->createMock(TransportInterface::class);
        $backup->expects($this->never())->method('send');

        $transport = new FailoverTransport([new FailoverTransport([$first, $backup], 60, new NullLogger(), false), $backup], 60, new NullLogger(), false);

        $this->expectExceptionObject($e);

        $transport->send(new RawMessage('test'));
    }

    public function testDisablingTheRetryOfUnconfirmedDeliveriesKeepsTheFailoverOfOtherFailures()
    {
        $first = $this->createStub(TransportInterface::class);
        $first->method('send')->willThrowException(new TransportException('Connection refused.'));
        $backup = $this->createMock(TransportInterface::class);
        $backup->expects($this->once())->method('send');

        new FailoverTransport([$first, $backup], 60, new NullLogger(), false)->send(new RawMessage('test'));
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
        $transport = new FailoverTransport($transports, 60, new NullLogger(), false);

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
