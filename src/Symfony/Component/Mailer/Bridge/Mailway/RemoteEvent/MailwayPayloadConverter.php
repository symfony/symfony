<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\RemoteEvent;

use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * @see https://mailway.net/docs/webhooks
 */
final class MailwayPayloadConverter implements PayloadConverterInterface
{
    public function convert(array $payload): RemoteEvent
    {
        return $this->convertRecipients($payload)[0];
    }

    /**
     * Returns one event for each recipient, because Mailway can report the outcome of several recipients at once.
     *
     * @return non-empty-list<RemoteEvent>
     *
     * @throws ParseException When the payload is not valid
     */
    public function convertRecipients(array $payload): array
    {
        if (!\is_string($payload['id'] ?? null) || !\is_string($payload['type'] ?? null) || !\is_array($payload['data'] ?? null)) {
            throw new ParseException('Payload is malformed.');
        }

        $type = $payload['type'];
        $data = $payload['data'];
        $id = $data['mail']['uid'] ?? null;

        $name = match ($type) {
            'mail.accepted' => MailerDeliveryEvent::RECEIVED,
            'mail.delivered' => MailerDeliveryEvent::DELIVERED,
            'mail.bounced' => 'transient' === ($data['bounce'] ?? null) ? MailerDeliveryEvent::DEFERRED : MailerDeliveryEvent::BOUNCE,
            'mail.delayed' => MailerDeliveryEvent::DEFERRED,
            // a provider refused the only recipient for good, and no "mail.bounced" follows
            'mail.failed' => 'provider_refused' === ($data['reason'] ?? null) ? MailerDeliveryEvent::BOUNCE : MailerDeliveryEvent::DROPPED,
            'mail.suppressed' => MailerDeliveryEvent::DROPPED,
            'mail.complained' => MailerEngagementEvent::SPAM,
            default => null,
        };

        // Symfony has no mailer event for the others, such as a test of the endpoint, and Mailway disables an endpoint that keeps refusing requests
        if (null === $name) {
            return [new RemoteEvent($type, \is_string($id) ? $id : $payload['id'], $payload)];
        }

        $recipients = $data['suppressed'] ?? $data['recipients'] ?? $data['mail']['to'] ?? [];
        $tags = $data['mail']['tags'] ?? [];
        $metadata = $data['mail']['metadata'] ?? [];

        if (!\is_string($id) || !\is_string($data['occurred_at'] ?? null) || !\is_array($tags) || !\is_array($metadata) || !\is_array($recipients) || !array_all($recipients, static fn ($recipient) => \is_string($recipient))) {
            throw new ParseException(\sprintf('The payload of the "%s" event is malformed.', $type));
        }

        if (!$date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $data['occurred_at'])) {
            throw new ParseException(\sprintf('Invalid date "%s".', $data['occurred_at']));
        }

        $events = [];
        foreach ($recipients ?: [''] as $recipient) {
            if (MailerEngagementEvent::SPAM === $name) {
                $event = new MailerEngagementEvent($name, $id, $payload);
            } else {
                $event = new MailerDeliveryEvent($name, $id, $payload);
                $event->setReason($this->getReason($type, $data, $recipient));
            }

            $event->setDate($date);
            $event->setRecipientEmail($recipient);
            $event->setTags($tags);
            $event->setMetadata($metadata);
            $events[] = $event;
        }

        return $events;
    }

    private function getReason(string $type, array $data, string $recipient): string
    {
        $diagnostic = $data['diagnostic'] ?? [];
        $reply = array_column($diagnostic['recipients'] ?? [], 'diagnostic_code', 'email')[$recipient] ?? null;

        return match ($type) {
            'mail.bounced' => $reply ?? $diagnostic['bounce_subtype'] ?? '',
            'mail.delayed' => $reply ?? $diagnostic['delay_type'] ?? $diagnostic['error_type'] ?? '',
            'mail.failed' => $data['error'] ?? $data['reason'] ?? '',
            'mail.suppressed' => 'suppressed',
            default => '',
        };
    }
}
