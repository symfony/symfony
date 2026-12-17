<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier;

use Psr\Container\ContainerInterface;
use Symfony\Component\Notifier\Channel\ChannelInterface;
use Symfony\Component\Notifier\Channel\ChannelPolicy;
use Symfony\Component\Notifier\Channel\ChannelPolicyInterface;
use Symfony\Component\Notifier\Channel\SmsChannel;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Notifier implements NotifierInterface, AdminRecipientsProviderInterface
{
    private array $adminRecipients = [];

    /**
     * @param ChannelInterface[]|ContainerInterface $channels
     */
    public function __construct(
        private array|ContainerInterface $channels,
        private readonly ?ChannelPolicyInterface $policy = null,
    ) {
    }

    public function send(Notification $notification, RecipientInterface ...$recipients): void
    {
        if (!$recipients) {
            $recipients = [new NoRecipient()];
        }

        foreach ($recipients as $recipient) {
            $this->notifyRecipient($notification, $recipient);
        }
    }

    public function addAdminRecipient(RecipientInterface $recipient): void
    {
        $this->adminRecipients[] = $recipient;
    }

    public function getAdminRecipients(): array
    {
        return $this->adminRecipients;
    }

    private function notifyRecipient(Notification $notification, RecipientInterface $recipient): void
    {
        $channels = $notification->getChannels($recipient);
        if (!$channels && !($channels = $this->policy?->getChannels($notification->getImportance()))) {
            if (null === $this->policy) {
                throw new LogicException(\sprintf('Unable to determine which channels to use to send the "%s" notification; you should either pass channels in the constructor, override its "getChannels()" method, or configure a "%s".', $notification::class, ChannelPolicy::class));
            }
            throw new LogicException(\sprintf('Unable to determine which channels to use to send the "%s" notification; the "%s" returns no channels for importance "%s"; you should either pass channels in the constructor, override its "getChannels()" method.', $notification::class, ChannelPolicy::class, $notification->getImportance()));
        }

        foreach ($channels as $channelName) {
            $transportName = null;
            if (false !== $pos = strpos($channelName, '/')) {
                $transportName = substr($channelName, $pos + 1);
                $channelName = substr($channelName, 0, $pos);
            }

            if (null === $channel = $this->getChannel($channelName)) {
                throw new LogicException(\sprintf('The "%s" channel does not exist.', $channelName));
            }

            if ($channel instanceof SmsChannel && $recipient instanceof NoRecipient) {
                throw new LogicException(\sprintf('The "%s" channel needs a Recipient.', $channelName));
            }

            if (!$channel->supports($notification, $recipient)) {
                throw new LogicException(\sprintf('The "%s" channel is not supported.', $channelName));
            }

            $channel->notify($notification, $recipient, $transportName);
        }
    }

    private function getChannel(string $name): ?ChannelInterface
    {
        if ($this->channels instanceof ContainerInterface) {
            return $this->channels->has($name) ? $this->channels->get($name) : null;
        }

        return $this->channels[$name] ?? null;
    }
}
