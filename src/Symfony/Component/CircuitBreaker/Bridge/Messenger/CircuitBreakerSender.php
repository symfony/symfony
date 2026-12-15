<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Bridge\Messenger;

use Symfony\Component\CircuitBreaker\CircuitBreakerInterface;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * @experimental
 */
final class CircuitBreakerSender implements SenderInterface
{
    public function __construct(
        private readonly SenderInterface $sender,
        private readonly CircuitBreakerInterface $breaker,
    ) {
    }

    public function send(Envelope $envelope): Envelope
    {
        try {
            return $this->breaker->execute(fn () => $this->sender->send($envelope));
        } catch (CircuitOpenException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }
}
