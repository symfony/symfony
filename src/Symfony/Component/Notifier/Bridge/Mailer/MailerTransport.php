<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Mailer;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @author James Hemery <james@yieldstudio.fr>
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class MailerTransport extends AbstractTransport
{
    protected const HOST = 'default';

    public function __construct(
        private MailerInterface $mailer,
        private string $to,
        private string $from,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct(null, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('mailer://%s?to=%s&from=%s', $this->getEndpoint(), $this->to, $this->from);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage || $message instanceof SmsMessage;
    }

    /**
     * @param MessageInterface|ChatMessage|SmsMessage $message
     *
     * @throws TransportExceptionInterface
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

        $email = (new Email())
            ->from($this->from)
            ->to($this->to)
            ->subject($subject)
            ->html($message->getSubject())
            ->text($message->getSubject());

        if ('default' !== $transportName = $this->getEndpoint()) {
            $email->getHeaders()->addTextHeader('X-Transport', $transportName);
        }

        $this->mailer->send($email);

        return new SentMessage($message, (string) $this);
    }
}
