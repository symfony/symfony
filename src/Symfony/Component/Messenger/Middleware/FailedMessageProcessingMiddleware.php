<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Middleware;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
class FailedMessageProcessingMiddleware implements MiddlewareInterface
{
    private ?array $failureTransportNames = null;

    /**
     * @param string[]|null $failureTransportNames The names of the failure transports, or null to trust the SentToFailureTransportStamp of messages received from any transport
     */
    public function __construct(?array $failureTransportNames = null)
    {
        $this->failureTransportNames = $failureTransportNames;
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $transportName = $envelope->last(ReceivedStamp::class)?->getTransportName();

        // look for messages received from a failure transport and decorated with the SentToFailureTransportStamp
        if (null !== $transportName && (null === $this->failureTransportNames || \in_array($transportName, $this->failureTransportNames, true)) && $sentToFailureStamp = $envelope->last(SentToFailureTransportStamp::class)) {
            // mark the message as "received" from the original transport
            // this guarantees the same behavior as when originally received
            $envelope = $envelope->with(new ReceivedStamp($sentToFailureStamp->getOriginalReceiverName()));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
