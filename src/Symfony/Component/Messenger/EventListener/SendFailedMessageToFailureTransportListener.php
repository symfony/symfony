<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\EventListener;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageSkipEvent;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Sends a rejected message to a "failure transport".
 *
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
class SendFailedMessageToFailureTransportListener implements EventSubscriberInterface
{
    public function __construct(
        private ContainerInterface $failureSenders,
        private ?LoggerInterface $logger = null,
        private array $failureTransportsByName = [],
    ) {
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        if (!$this->failureSenders->has($event->getReceiverName())) {
            return;
        }

        $failureSender = $this->failureSenders->get($event->getReceiverName());

        $envelope = $event->getEnvelope();

        // avoid re-sending to the failed sender: when the envelope has already been marked as sent
        // to the failure transport of the current receiver (either by a previous run or manually
        // from a subscriber that wants to opt out of the failure transport)
        if (($stamp = $envelope->last(SentToFailureTransportStamp::class)) && $stamp->getOriginalReceiverName() === $event->getReceiverName()) {
            return;
        }
        if (($this->failureTransportsByName[$event->getReceiverName()] ?? null) === $event->getReceiverName()) {
            return;
        }

        $envelope = $envelope->with(
            new SentToFailureTransportStamp($event->getReceiverName()),
            new DelayStamp(0),
            new RedeliveryStamp(0)
        );

        $this->logger?->info('Rejected message {class} will be sent to the failure transport {transport}.', [
            'class' => $envelope->getMessage()::class,
            'transport' => $failureSender::class,
        ]);

        $failureSender->send($envelope);
    }

    public function onMessageSkip(WorkerMessageSkipEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $senderName = $event->getReceiverName();

        if ($envelope->last(SentToFailureTransportStamp::class)) {
            $envelope = $envelope->with(new SentToFailureTransportStamp($senderName));
            $failureTransportName = $this->failureSenders->has($senderName) ? null : $envelope->last(ReceivedStamp::class)?->getTransportName();
        } else {
            $failureTransportName = $senderName;
        }

        // a message that was not sent to the failure transport after failing, or whose original transport has no failure transport anymore,
        // goes back to the failure transport it was received from, whose sender is keyed by the transports that fail to it
        if (false !== $transportName = array_search($failureTransportName, $this->failureTransportsByName, true)) {
            $senderName = $transportName;
        }

        if (!$this->failureSenders->has($senderName)) {
            throw new RuntimeException(\sprintf('Cannot requeue the skipped message because no failure sender is configured for "%s".', $senderName));
        }

        $envelope = $this->failureSenders->get($senderName)->send($envelope->with(new DelayStamp(0)));

        if ($messageIdStamp = $envelope->last(TransportMessageIdStamp::class)) {
            $event->addStamps($messageIdStamp);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageFailedEvent::class => ['onMessageFailed', -100],
            WorkerMessageSkipEvent::class => ['onMessageSkip', -100],
        ];
    }
}
