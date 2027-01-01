<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Bridge\Mailer;

use Symfony\Component\CircuitBreaker\CircuitBreakerInterface;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\StoppableTransportInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * @experimental
 */
final class CircuitBreakerTransport implements StoppableTransportInterface
{
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly CircuitBreakerInterface $breaker,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $permit = $this->breaker->acquire();
        } catch (CircuitOpenException $e) {
            // Let FailoverTransport select another provider.
            throw new TransportException($e->getMessage(), 0, $e);
        }

        try {
            $sent = $this->transport->send($message, $envelope);
        } catch (\Throwable $e) {
            $this->breaker->complete($permit, $e instanceof TransportExceptionInterface ? Outcome::Failure : Outcome::Ignored);

            throw $e;
        }

        // A message listener can cancel delivery before contacting the provider.
        $this->breaker->complete($permit, null === $sent ? Outcome::Ignored : Outcome::Success);

        return $sent;
    }

    public function stop(): void
    {
        if ($this->transport instanceof StoppableTransportInterface) {
            $this->transport->stop();
        }
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
