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

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\MessageSentToTransportsEvent;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Exception\NoSenderForMessageException;
use Symfony\Component\Messenger\Stamp\BatchStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

/**
 * @author Samuel Roze <samuel.roze@gmail.com>
 * @author Tobias Schultze <http://tobion.de>
 */
class SendMessageMiddleware implements MiddlewareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private SendersLocatorInterface $sendersLocator,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private bool $allowNoSenders = true,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $context = [
            'class' => $envelope->getMessage()::class,
        ];

        $relayStamp = null;

        if (!($receivedStamp = $envelope->last(ReceivedStamp::class)) || (null !== $envelope->last(RedispatchStamp::class) && $envelope->last(TrustStamp::class)?->isTrusted())) {
            $senders = $this->sendersLocator->getSenders($envelope);
        } elseif (($relayStamp = $envelope->last(OutboxStamp::class)) && $relayStamp->getTransportName() !== $receivedStamp->getTransportName() && $senders = $this->getOutboxSenders($envelope, $relayStamp, $context)) {
            $this->logger?->info('Forwarding message {class} from the outbox to {alias}', $context + ['alias' => $relayStamp->getTransportName()]);
        } else {
            // it's a received message, do not send it back
            if (!$envelope->all(FlushBatchHandlersStamp::class)) {
                $this->logger?->info('Received message {class}', $context);
            }

            return $stack->next()->handle($envelope, $stack);
        }

        $senders = \is_array($senders) ? $senders : iterator_to_array($senders);

        if (!$senders) {
            if (!$this->allowNoSenders) {
                throw new NoSenderForMessageException(\sprintf('No sender for message "%s".', $context['class']));
            }

            return $stack->next()->handle($envelope, $stack);
        }

        // the redispatch is done once sent: transports that keep the envelope as is, like the sync one, must not trigger it again
        $envelope = $envelope->withoutAll(RedispatchStamp::class);

        if (null !== $this->eventDispatcher) {
            $event = new SendMessageToTransportsEvent($envelope, $senders);
            $this->eventDispatcher->dispatch($event);
            $envelope = $event->getEnvelope();

            // the sender tells a relayed message from a new one by this stamp
            if ($relayStamp && $relayStamp !== $envelope->last(OutboxStamp::class)) {
                $envelope = $envelope->withoutAll(OutboxStamp::class)->with($relayStamp);
            }
        }

        if ($envelope->last(BatchStamp::class)?->defer($envelope, $senders, $this->eventDispatcher)) {
            foreach ($senders as $alias => $sender) {
                $this->logger?->info('Batching message {class} with {alias} sender using {sender}', $context + ['alias' => $alias, 'sender' => $sender::class]);
                $envelope = $envelope->with(new SentStamp($sender::class, \is_string($alias) ? $alias : null));
            }

            return $envelope;
        }

        foreach ($senders as $alias => $sender) {
            $this->logger?->info('Sending message {class} with {alias} sender using {sender}', $context + ['alias' => $alias, 'sender' => $sender::class]);
            $envelope = $sender->send($envelope->with(new SentStamp($sender::class, \is_string($alias) ? $alias : null)));
        }

        $this->eventDispatcher?->dispatch(new MessageSentToTransportsEvent($envelope, $senders));

        // message should only be sent and not be handled by the next middleware
        return $envelope;
    }

    private function getOutboxSenders(Envelope $envelope, OutboxStamp $relayStamp, array $context): array
    {
        $senders = $this->sendersLocator->getSenders($envelope->with(new TransportNamesStamp($relayStamp->getTransportName())));
        $senders = \is_array($senders) ? $senders : iterator_to_array($senders);

        // any transport can receive an OutboxStamp: only the outbox of the transport it names gets the message forwarded
        if (!$senders || array_any($senders, static fn ($sender): bool => !$sender instanceof OutboxSender || !$sender->canForward($envelope))) {
            $this->logger?->warning('Not forwarding message {class} to {alias}: it was not received from the outbox of that transport', $context + ['alias' => $relayStamp->getTransportName()]);

            return [];
        }

        return $senders;
    }
}
