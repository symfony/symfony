<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Resend\RemoteEvent;

use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;

final class ResendPayloadConverter implements PayloadConverterInterface
{
    public function convert(array $payload): AbstractMailerEvent
    {
        if (\in_array($payload['type'], ['email.sent', 'email.delivered', 'email.delivery_delayed', 'email.bounced', 'email.failed', 'email.suppressed'], true)) {
            $name = match ($payload['type']) {
                'email.sent' => MailerDeliveryEvent::RECEIVED,
                'email.delivered' => MailerDeliveryEvent::DELIVERED,
                'email.delivery_delayed' => MailerDeliveryEvent::DEFERRED,
                'email.bounced' => MailerDeliveryEvent::BOUNCE,
                'email.failed', 'email.suppressed' => MailerDeliveryEvent::DROPPED,
            };

            $event = new MailerDeliveryEvent($name, $payload['data']['email_id'], $payload);
            $event->setReason(match ($payload['type']) {
                'email.bounced' => $payload['data']['bounce']['message'] ?? '',
                'email.failed' => $payload['data']['failed']['reason'] ?? '',
                'email.suppressed' => $payload['data']['suppressed']['message'] ?? '',
                default => '',
            });
        } else {
            $name = match ($payload['type']) {
                'email.clicked' => MailerEngagementEvent::CLICK,
                'email.opened' => MailerEngagementEvent::OPEN,
                'email.complained' => MailerEngagementEvent::SPAM,
                default => throw new ParseException(\sprintf('Unsupported event "%s".', $payload['type'])),
            };
            $event = new MailerEngagementEvent($name, $payload['data']['email_id'], $payload);
        }

        // RFC 3339 allows any number of fraction digits, PHP parses up to 6
        $createdAt = preg_replace('/(\.\d{6})\d+/', '$1', $payload['created_at']);
        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $createdAt)
            ?: \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $createdAt);

        if (!$date) {
            throw new ParseException(\sprintf('Invalid date "%s".', $payload['created_at']));
        }

        $event->setDate($date);
        $event->setRecipientEmail(implode(', ', $payload['data']['to']));
        $event->setMetadata($payload['data']);

        return $event;
    }
}
