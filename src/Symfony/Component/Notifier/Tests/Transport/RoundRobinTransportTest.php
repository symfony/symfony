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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\RoundRobinTransport;
use Symfony\Component\Notifier\Transport\TransportInterface;

class RoundRobinTransportTest extends TestCase
{
    public function testSendWhenTheOnlySupportingTransportIsDead()
    {
        $sms = new DummyMessage();
        $chat = new DummyMessage();
        $calls = 0;

        $smsTransport = $this->createStub(TransportInterface::class);
        $smsTransport->method('supports')->willReturnCallback(static fn (MessageInterface $message) => $message === $sms);
        $smsTransport->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));

        $chatTransport = $this->createStub(TransportInterface::class);
        $chatTransport->method('supports')->willReturnCallback(static function (MessageInterface $message) use ($chat, &$calls) {
            if (++$calls > 10) {
                throw new \LogicException('The transport selection did not stop after a full pass.');
            }

            return $message === $chat;
        });
        $chatTransport->method('send')->willReturn(new SentMessage($chat, 'chat'));

        $t = new class([$smsTransport, $chatTransport]) extends RoundRobinTransport {
            protected function getInitialCursor(): int
            {
                return 0;
            }
        };

        try {
            $t->send($sms);
            $this->fail('The SMS transport is down.');
        } catch (RuntimeException $e) {
            $this->assertSame('All transports failed.', $e->getMessage());
        }

        $this->assertSame('chat', $t->send($chat)->getTransport());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send($sms);
    }

    public function testSendKeepsSkippingDeadTransportsThatDoNotSupportTheMessage()
    {
        $sms = new DummyMessage();
        $chat = new DummyMessage();

        $smsTransport = $this->createMock(TransportInterface::class);
        $smsTransport->method('supports')->willReturnCallback(static fn (MessageInterface $message) => $message === $sms);
        $smsTransport->expects($this->exactly(2))->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));

        $deadChatTransport = $this->createMock(TransportInterface::class);
        $deadChatTransport->method('supports')->willReturnCallback(static fn (MessageInterface $message) => $message === $chat);
        $deadChatTransport->expects($this->once())->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));

        $chatTransport = $this->createMock(TransportInterface::class);
        $chatTransport->method('supports')->willReturnCallback(static fn (MessageInterface $message) => $message === $chat);
        $chatTransport->expects($this->exactly(2))->method('send')->willReturn(new SentMessage($chat, 'chat'));

        $t = new RoundRobinTransport([$smsTransport, $deadChatTransport, $chatTransport]);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);

        $t->send($chat);

        for ($i = 0; $i < 2; ++$i) {
            try {
                $t->send($sms);
                $this->fail('The SMS transport is down.');
            } catch (RuntimeException $e) {
                $this->assertSame('All transports failed.', $e->getMessage());
            }
        }

        $t->send($chat);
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
        $t = new RoundRobinTransport([$t1, $t2], 0);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('All transports failed.');

        $t->send(new DummyMessage());
    }

    public function testSendRetriesADeadTransportWhenItsRetryPeriodEndsWhileTheOthersFail()
    {
        $message = new DummyMessage();

        $t1 = $this->createMock(TransportInterface::class);
        $t1->method('supports')->willReturn(true);
        $t1->expects($this->once())->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));
        $t2 = $this->createMock(TransportInterface::class);
        $t2->method('supports')->willReturn(true);
        $t2->expects($this->once())->method('send')->willReturn(new SentMessage($message, 't2'));
        $deadTransports = new \SplObjectStorage();
        $deadTransports[$t2] = \INF;
        $t3 = $this->createMock(TransportInterface::class);
        $t3->method('supports')->willReturn(true);
        $t3->expects($this->once())->method('send')->willReturnCallback(function () use ($t2, $deadTransports) {
            // the retry period of $t2 ends
            $deadTransports[$t2] = 0.0;
            usleep(1000);
            throw $this->createStub(TransportExceptionInterface::class);
        });
        $t = new RoundRobinTransport([$t1, $t2, $t3], 0);
        $p = new \ReflectionProperty($t, 'cursor');
        $p->setValue($t, 0);
        $p = new \ReflectionProperty($t, 'deadTransports');
        $p->setValue($t, $deadTransports);

        $this->assertSame('t2', $t->send($message)->getTransport());
    }
}
