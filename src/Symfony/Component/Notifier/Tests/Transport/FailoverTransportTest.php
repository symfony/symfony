<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Exception\UnregisteredRecipientException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\FailoverTransport;
use Symfony\Component\Notifier\Transport\RoundRobinTransport;
use Symfony\Component\Notifier\Transport\TransportInterface;

class FailoverTransportTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testSendNoTransports()
    {
        $this->expectException(LogicException::class);

        new FailoverTransport([]);
    }

    public function testToString()
    {
        $t1 = $this->createMock(TransportInterface::class);
        $t1->expects($this->once())->method('__toString')->willReturn('t1://local');

        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->once())->method('__toString')->willReturn('t2://local');

        $t = new FailoverTransport([$t1, $t2]);

        $this->assertSame('t1://local || t2://local', (string) $t);
    }

    public function testSendMessageNotSupportedByAnyTransport()
    {
        $t1 = $this->createStub(TransportInterface::class);
        $t2 = $this->createStub(TransportInterface::class);

        $t = new FailoverTransport([$t1, $t2]);

        $this->expectException(LogicException::class);

        $t->send(new DummyMessage());
    }

    public function testFailoverAfterWrappedHttpTransportFailure()
    {
        $message = new DummyMessage();
        $first = $this->createStub(TransportInterface::class);
        $first->method('supports')->willReturn(true);
        $first->method('send')->willThrowException(new RuntimeException('Request failed', 0, new \Symfony\Component\HttpClient\Exception\TransportException('Connection failed')));

        $second = $this->createMock(TransportInterface::class);
        $second->method('supports')->willReturn(true);
        $second->expects($this->once())->method('send')->willReturn($sent = new SentMessage($message, 'fallback'));

        $this->assertSame($sent, (new FailoverTransport([$first, $second]))->send($message));
    }

    public function testFailoverAfterFilteringTransports()
    {
        $first = $this->createStub(TransportInterface::class);
        $first->method('supports')->willReturn(true);
        $first->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));
        $backup = $this->createMock(TransportInterface::class);
        $backup->method('supports')->willReturn(true);
        $backup->expects($this->once())->method('send')->willReturn(new SentMessage(new DummyMessage(), 'backup'));

        $transport = new FailoverTransport([0 => $first, 2 => $backup]);
        $transport->send(new DummyMessage());
    }

    public function testSendFirstWork()
    {
        $message = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturnMap([
            [$message, true],
        ]);
        $t1->expects($this->exactly(3))->method('send')->with($message)->willReturn(new SentMessage($message, 'test'));

        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->never())->method('send');

        $t = new FailoverTransport([$t1, $t2]);

        $t->send($message);
        $t->send($message);
        $t->send($message);
    }

    public function testSwitchesToATransportSupportingTheNextMessage()
    {
        $first = new DummyMessage();
        $second = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturnCallback(static fn (MessageInterface $message) => $message === $first);
        $t1->expects($this->once())->method('send')->with($first)->willReturn(new SentMessage($first, 't1'));

        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturnCallback(static fn (MessageInterface $message) => $message === $second);
        $t2->expects($this->once())->method('send')->with($second)->willReturn(new SentMessage($second, 't2'));

        $t = new FailoverTransport([$t1, $t2]);

        $this->assertSame('t1', $t->send($first)->getTransport());
        $this->assertSame('t2', $t->send($second)->getTransport());
    }

    public function testFailoverAfterAllTransportsInAGroupFail()
    {
        $message = new DummyMessage();
        $primary = $this->createMock(TransportInterface::class);
        $primary->method('supports')->willReturn(true);
        $primary->expects($this->once())->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));

        $backup = $this->createMock(TransportInterface::class);
        $backup->method('supports')->willReturn(true);
        $backup->expects($this->once())->method('send')->willReturn(new SentMessage($message, 'backup'));

        $transport = new FailoverTransport([new RoundRobinTransport([$primary]), $backup]);

        $this->assertSame('backup', $transport->send($message)->getTransport());
    }

    public function testSendAllDead()
    {
        $message = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturnMap([
            [$message, true],
        ]);
        $t1->expects($this->once())->method('send')->with($message)->willThrowException($this->createStub(TransportExceptionInterface::class));

        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturnMap([
            [$message, true],
        ]);
        $t2->expects($this->once())->method('send')->with($message)->willThrowException($this->createStub(TransportExceptionInterface::class));

        $t = new FailoverTransport([$t1, $t2]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send($message);
    }

    public function testSendAfterAllTransportsFailed()
    {
        $rejected = new DummyMessage();
        $accepted = new DummyMessage();
        $send = function (MessageInterface $message) use ($rejected) {
            if ($message === $rejected) {
                throw $this->createStub(TransportExceptionInterface::class);
            }

            return new SentMessage($message, 'test');
        };

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturn(true);
        $t1->expects($this->exactly(2))->method('send')->willReturnCallback($send);
        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturn(true);
        $t2->expects($this->once())->method('send')->willReturnCallback($send);
        $t = new FailoverTransport([$t1, $t2]);

        try {
            $t->send($rejected);
            $this->fail('The expected exception was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('All transports failed.', $e->getMessage());
        }

        $this->assertSame($accepted, $t->send($accepted)->getOriginalMessage());
    }

    public function testNestedRecoveryDoesNotRetryTheOuterMessage()
    {
        $failure = $this->createStub(TransportExceptionInterface::class);
        $first = $this->createMock(TransportInterface::class);
        $second = $this->createMock(TransportInterface::class);
        $first->method('supports')->willReturn(true);
        $second->method('supports')->willReturn(true);
        $transport = new FailoverTransport([$first, $second], 1);
        $first->expects($this->exactly(2))->method('send')->willReturnCallback(static function (MessageInterface $message) use ($failure) {
            static $failed = false;
            if ($failed) {
                return new SentMessage($message, 'primary');
            }

            $failed = true;
            throw $failure;
        });
        $second->expects($this->exactly(2))->method('send')->willReturnCallback(static function () use ($transport, $failure) {
            static $nested = false;
            if (!$nested) {
                $nested = true;
                sleep(2);
                $transport->send(new DummyMessage());
            }

            throw $failure;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');
        $transport->send(new DummyMessage());
    }

    public function testNestedSendDoesNotRestartFailoverForTheOuterMessage()
    {
        $failure = $this->createStub(TransportExceptionInterface::class);
        $first = $this->createMock(TransportInterface::class);
        $second = $this->createMock(TransportInterface::class);
        $first->method('supports')->willReturn(true);
        $second->method('supports')->willReturn(true);
        $transport = new FailoverTransport([$first, $second], 1);
        $first->expects($this->once())->method('send')->willThrowException($failure);
        $second->expects($this->exactly(2))->method('send')->willReturnCallback(static function (MessageInterface $message) use ($transport, $failure) {
            static $nested = false;
            if ($nested) {
                return new SentMessage($message, 'fallback');
            }

            $nested = true;
            $transport->send(new DummyMessage());
            sleep(2);

            throw $failure;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');
        $transport->send(new DummyMessage());
    }

    public function testSendTriesEachTransportOnceWhenFailuresLastLongerThanTheRetryPeriod()
    {
        $fail = function () {
            usleep(1000);
            throw $this->createStub(TransportExceptionInterface::class);
        };

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturn(true);
        $t1->expects($this->once())->method('send')->willReturnCallback($fail);
        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturn(true);
        $t2->expects($this->once())->method('send')->willReturnCallback($fail);
        $t = new FailoverTransport([$t1, $t2], 0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send(new DummyMessage());
    }

    public function testSendOneDead()
    {
        $message = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturnMap([
            [$message, true],
        ]);
        $t1->expects($this->once())->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));

        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturnMap([
            [$message, true],
        ]);
        $t2->expects($this->exactly(1))->method('send')->with($message)->willReturn(new SentMessage($message, 'test'));

        $t = new FailoverTransport([$t1, $t2]);

        $t->send($message);
    }

    #[DataProvider('provideHttpClientErrors')]
    public function testSwitchesToTheNextTransportOnHttpClientErrors(MockResponse $response)
    {
        $message = new DummyMessage();

        $t1 = $this->createStub(TransportInterface::class);
        $t1->method('supports')->willReturn(true);
        $t1->method('send')->willReturnCallback(static function () use ($response) {
            (new MockHttpClient($response))->request('POST', 'https://example.com')->toArray();
        });

        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturn(true);
        $t2->expects($this->once())->method('send')->with($message)->willReturn($sentMessage = new SentMessage($message, 'nothing'));

        $this->assertSame($sentMessage, (new FailoverTransport([$t1, $t2]))->send($message));
    }

    public static function provideHttpClientErrors(): iterable
    {
        yield 'network error' => [new MockResponse('', ['error' => 'Could not resolve host.'])];
        yield 'server error' => [new MockResponse('{}', ['http_code' => 503])];
        yield 'response that is not JSON' => [new MockResponse('<h1>Bad Gateway</h1>')];
    }

    public function testUnregisteredRecipientDoesNotMakeTheTransportDead()
    {
        $message = new DummyMessage();
        $exception = new UnregisteredRecipientException('Unable to send the message.', (new MockHttpClient())->request('POST', 'https://example.com'));

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturn(true);
        $t1->expects($this->exactly(2))->method('send')->with($message)->willReturnOnConsecutiveCalls($this->throwException($exception), new SentMessage($message, 'n1'));
        $t2 = $this->createMock(TransportInterface::class);
        $t2->expects($this->never())->method('send');

        $t = new FailoverTransport([$t1, $t2]);

        try {
            $t->send($message);
            $this->fail('The send to an unregistered recipient should not have succeeded.');
        } catch (UnregisteredRecipientException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame('n1', $t->send($message)->getTransport());
    }

    public function testSendAllDeadWithinRetryPeriod()
    {
        $clock = self::mockTime();

        $message = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturnMap([
            [$message, true],
        ]);
        $t1->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));
        $t1->expects($this->once())->method('send');
        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturnMap([
            [$message, true],
        ]);

        $t2->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function () use ($message) {
                static $call = 0;

                if (3 === ++$call) {
                    throw $this->createStub(TransportExceptionInterface::class);
                }

                return new SentMessage($message, 't2');
            });
        $t = new FailoverTransport([$t1, $t2], 40);
        $t->send($message);
        $clock->sleep(4);
        $t->send($message);
        $clock->sleep(4);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send($message);
    }

    public function testSendOneDeadButRecover()
    {
        $clock = self::mockTime();

        $message = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturnMap([
            [$message, true],
        ]);

        $t1->expects($this->exactly(2))->method('send')
            ->willReturnCallback(function () use ($message) {
                static $call = 0;

                if (1 === ++$call) {
                    throw $this->createStub(TransportExceptionInterface::class);
                }

                return new SentMessage($message, 't1');
            });
        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturnMap([
            [$message, true],
        ]);

        $t2->expects($this->exactly(2))->method('send')->willReturnCallback(function () use ($message) {
            static $call = 0;

            if (1 === ++$call) {
                return new SentMessage($message, 't1');
            }

            throw $this->createStub(TransportExceptionInterface::class);
        });

        $t = new FailoverTransport([$t1, $t2], 1);

        $t->send($message);
        $clock->sleep(2);
        $t->send($message);
    }
}
