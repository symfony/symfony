<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Tests\Bridge\Mailer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\CircuitBreaker\Bridge\Mailer\CircuitBreakerTransport;
use Symfony\Component\CircuitBreaker\CircuitBreaker;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\CircuitBreaker\Storage\InMemoryStateStore;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;

class CircuitBreakerTransportTest extends TestCase
{
    public function testClosingTransportsStopsDecoratedSmtpTransports()
    {
        $primary = $this->createMock(SmtpTransport::class);
        $primary->expects($this->once())->method('stop');
        $backup = $this->createMock(SmtpTransport::class);
        $backup->expects($this->once())->method('stop');

        $transports = new Transports([
            'primary' => new CircuitBreakerTransport($primary, new CircuitBreaker(new InMemoryStateStore())),
            'backup' => new FailoverTransport([new CircuitBreakerTransport($backup, new CircuitBreaker(new InMemoryStateStore()))]),
        ]);
        $transports->close();
    }

    public function testFailoverCanSelectBackupWithoutCallingAnOpenPrimary()
    {
        $message = (new Email())->from('a@example.org')->to('b@example.org')->text('Order received');
        $primary = $this->createMock(TransportInterface::class);
        $primary->method('__toString')->willReturn('primary');
        $primary->expects($this->once())->method('send')->willThrowException($failure = new TransportException('Unavailable'));
        $primary = new CircuitBreakerTransport($primary, $breaker = new CircuitBreaker(new InMemoryStateStore(1)));
        $backup = new CircuitBreakerTransport(new NullTransport(), new CircuitBreaker(new InMemoryStateStore(1)));

        try {
            $primary->send($message);
            $this->fail('The provider exception should propagate.');
        } catch (TransportException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertNotNull((new FailoverTransport([$primary, $backup]))->send($message));
        $this->expectException(CircuitOpenException::class);
        $breaker->acquire();
    }

    public function testCancelledDeliveryDoesNotResetTheFailureCount()
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturn(null);
        $breaker = new CircuitBreaker(new InMemoryStateStore(2));
        $breaker->complete($breaker->acquire(), Outcome::Failure);
        $this->assertNull((new CircuitBreakerTransport($transport, $breaker))->send(new Email()));
        $breaker->complete($breaker->acquire(), Outcome::Failure);

        $this->expectException(CircuitOpenException::class);
        $breaker->acquire();
    }
}
