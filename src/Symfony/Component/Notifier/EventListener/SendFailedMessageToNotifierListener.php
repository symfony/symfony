<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Notifier\Messenger\FailureNotificationStamp;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;

/**
 * Sends a rejected message to the notifier.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class SendFailedMessageToNotifierListener implements EventSubscriberInterface
{
    private bool $isNotifying = false;

    public function __construct(
        private NotifierInterface $notifier,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        // when a channel is down, notifying that its notifications fail would never end
        if ($event->getEnvelope()->last(FailureNotificationStamp::class)) {
            return;
        }

        $throwable = $event->getThrowable();
        if ($throwable instanceof HandlerFailedException) {
            $exceptions = $throwable->getWrappedExceptions();
            $throwable = $exceptions[array_key_first($exceptions)];
        }
        $envelope = $event->getEnvelope();
        $notification = Notification::fromThrowable($throwable)->importance(Notification::IMPORTANCE_HIGH);
        $notification->subject(\sprintf('A "%s" message has just failed: %s.', $envelope->getMessage()::class, $notification->getSubject()));

        $recipients = method_exists($this->notifier, 'getAdminRecipients') ? $this->notifier->getAdminRecipients() : [];

        $this->isNotifying = true;
        try {
            $this->notifier->send($notification, ...$recipients);
        } catch (\Throwable $e) {
            // the worker must still send the message to the failure transport and remove it from its own transport
            $this->logger?->error('Error thrown while sending a notification about the failure of message {class}. Error: "{error}"', ['class' => $envelope->getMessage()::class, 'error' => $e->getMessage(), 'exception' => $e]);
        } finally {
            $this->isNotifying = false;
        }
    }

    public function onSendMessageToTransports(SendMessageToTransportsEvent $event): void
    {
        if ($this->isNotifying) {
            $event->setEnvelope($event->getEnvelope()->with(new FailureNotificationStamp()));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageFailedEvent::class => 'onMessageFailed',
            SendMessageToTransportsEvent::class => 'onSendMessageToTransports',
        ];
    }
}
