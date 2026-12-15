<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Tests\Bridge\Messenger;

use PHPUnit\Framework\TestCase;
use Symfony\Component\CircuitBreaker\Bridge\Messenger\CircuitBreakerSender;
use Symfony\Component\CircuitBreaker\CircuitBreaker;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Storage\InMemoryStateStore;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

class CircuitBreakerSenderTest extends TestCase
{
    public function testRejectsPublishesDuringCooldownAndPreservesTheEnvelopeOnRecovery(): void
    {
        $message = new Envelope(new \stdClass());
        $sent = $message->with(new TransportMessageIdStamp('42'));
        $failure = new TransportException('Broker unreachable');
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->exactly(2))->method('send')->with($this->identicalTo($message))->willReturnOnConsecutiveCalls($this->throwException($failure), $sent);
        $sender = new CircuitBreakerSender($sender, new CircuitBreaker(new InMemoryStateStore(1, 10, clock: $clock = new MockClock())));

        try {
            $sender->send($message);
            $this->fail('The original failure should propagate.');
        } catch (TransportException $e) {
            $this->assertSame($failure, $e);
        }

        try {
            $sender->send($message);
            $this->fail('The circuit should reject this publish.');
        } catch (TransportException $e) {
            $this->assertInstanceOf(CircuitOpenException::class, $e->getPrevious());
        }

        $clock->sleep(10);
        $this->assertSame($sent, $sender->send($message));
    }
}
