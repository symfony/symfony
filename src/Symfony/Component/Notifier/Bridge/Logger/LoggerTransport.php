<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Logger;

use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @author James Hemery <james@yieldstudio.fr>
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class LoggerTransport extends AbstractTransport
{
    protected const HOST = 'default';

    public function __construct(
        private LoggerInterface $logger,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct(null, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('logger://%s', $this->getEndpoint());
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage || $message instanceof SmsMessage;
    }

    /**
     * @param MessageInterface|ChatMessage|SmsMessage $message
     */
    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$this->supports($message)) {
            throw new UnsupportedMessageTypeException(__CLASS__, \sprintf('"%s" or "%s"', ChatMessage::class, SmsMessage::class), $message);
        }

        $subject = match (true) {
            $message instanceof SmsMessage => \sprintf('New SMS on phone number: %s', $message->getPhone()),
            null !== $message->getRecipientId() => \sprintf('New Chat message for recipient: %s', $message->getRecipientId()),
            default => 'New Chat message without specified recipient!',
        };

        $this->logger->info(\sprintf('%s: %s', $subject, $message->getSubject()));

        return new SentMessage($message, (string) $this);
    }
}
