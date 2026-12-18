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
}
