<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sweego\RemoteEvent;

use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;

final class SweegoPayloadConverter implements PayloadConverterInterface
{
    public function convert(array $payload): AbstractMailerEvent
    {
        if (\in_array($payload['event_type'], ['email_sent', 'delivered', 'soft-bounce', 'soft_bounce', 'hard_bounce'], true)) {
            $name = match ($payload['event_type']) {
                'email_sent' => MailerDeliveryEvent::RECEIVED,
                'delivered' => MailerDeliveryEvent::DELIVERED,
                'soft-bounce', 'soft_bounce', 'hard_bounce' => MailerDeliveryEvent::BOUNCE,
            };

            $event = new MailerDeliveryEvent($name, $payload['headers']['x-transaction-id'], $payload);
        } else {
            $name = match ($payload['event_type']) {
                'list_unsub' => MailerEngagementEvent::UNSUBSCRIBE,
                'complaint' => MailerEngagementEvent::SPAM,
                'email_clicked' => MailerEngagementEvent::CLICK,
                'email_opened' => MailerEngagementEvent::OPEN,
                default => throw new ParseException(\sprintf('Unsupported event "%s".', $payload['event_type'])),
            };

            $event = new MailerEngagementEvent($name, $payload['headers']['x-transaction-id'], $payload);
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $payload['timestamp'])
            ?: \DateTimeImmutable::createFromFormat(\DATE_ATOM, $payload['timestamp']);

        if (!$date) {
            throw new ParseException(\sprintf('Invalid date "%s".', $payload['timestamp']));
        }

        $event->setDate($date);
        $event->setRecipientEmail($payload['recipient']);
        $event->setMetadata($payload['headers']);

        return $event;
    }
}
