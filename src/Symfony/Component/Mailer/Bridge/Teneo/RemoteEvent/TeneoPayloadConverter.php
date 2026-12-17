<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\RemoteEvent;

use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Converts one event of a Teneo webhook batch.
 *
 * @author Bram Van Daele <bram@teneo.be>
 */
final class TeneoPayloadConverter implements PayloadConverterInterface
{
    public function convert(array $payload): RemoteEvent
    {
        if (!isset($payload['id'], $payload['type'], $payload['timestamp'], $payload['data']) || !\is_string($payload['id']) || !\is_string($payload['type']) || !\is_string($payload['timestamp']) || !\is_array($payload['data'])) {
            throw new ParseException('The payload is malformed.');
        }

        $event = match ($payload['type']) {
            'message.delivered' => new MailerDeliveryEvent(MailerDeliveryEvent::DELIVERED, $this->getId($payload), $payload),
            'message.bounced', 'message.expired' => new MailerDeliveryEvent(MailerDeliveryEvent::BOUNCE, $this->getId($payload), $payload),
            'message.dropped' => new MailerDeliveryEvent(MailerDeliveryEvent::DROPPED, $this->getId($payload), $payload),
            'message.complained' => new MailerEngagementEvent(MailerEngagementEvent::SPAM, $this->getId($payload), $payload),
            'message.opened' => new MailerEngagementEvent(MailerEngagementEvent::OPEN, $this->getId($payload), $payload),
            'message.clicked' => new MailerEngagementEvent(MailerEngagementEvent::CLICK, $this->getId($payload), $payload),
            // the test event and any type added later still reach the application
            default => new RemoteEvent($payload['type'], $payload['id'], $payload),
        };

        if (!$event instanceof AbstractMailerEvent) {
            return $event;
        }

        $data = $payload['data'];
        $message = \is_array($data['message'] ?? null) ? $data['message'] : [];

        if (!$date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $payload['timestamp'])) {
            throw new ParseException(\sprintf('Invalid date "%s".', $payload['timestamp']));
        }

        $event->setDate($date);

        // a complaint has no recipient address
        if (\is_string($message['to'] ?? null)) {
            $event->setRecipientEmail($message['to']);
        }

        if ($event instanceof MailerDeliveryEvent) {
            match ($payload['type']) {
                'message.bounced', 'message.expired' => $event->setReason(\is_string($data['delivery']['smtp_response'] ?? null) ? $data['delivery']['smtp_response'] : ''),
                'message.dropped' => $event->setReason(\is_string($data['drop']['reason'] ?? null) ? $data['drop']['reason'] : ''),
                default => null,
            };
        }

        [$tags, $senderMetadata, $headers] = $this->readHeaders(\is_array($message['headers'] ?? null) ? $message['headers'] : []);

        $event->setTags($tags);
        $event->setMetadata($this->getMetadata($payload, $message, $headers, $senderMetadata));

        return $event;
    }

    /**
     * Without its angle brackets, the Message-ID header is the id of the SentMessage, whichever transport sent the email.
     */
    private function getId(array $payload): string
    {
        $messageId = $payload['data']['message']['message_id'] ?? null;

        if (!\is_string($messageId) || '' === $messageId) {
            return $payload['id'];
        }

        return str_starts_with($messageId, '<') && str_ends_with($messageId, '>') ? substr($messageId, 1, -1) : $messageId;
    }

    private function getMetadata(array $payload, array $message, array $headers, array $senderMetadata): array
    {
        $metadata = $headers;
        $metadata['event_id'] = $payload['id'];

        if (isset($message['relay_account'])) {
            $metadata['relay_account'] = $message['relay_account'];
        }

        if (\is_array($bounce = $payload['data']['bounce'] ?? null)) {
            $metadata['bounce_category'] = $bounce['category'] ?? null;
            $metadata['bounce_permanent'] = $bounce['permanent'] ?? null;
            $metadata['bounce_suppress'] = $bounce['suppress'] ?? null;
        }

        // the keys of the sender win over every other entry
        return array_replace($metadata, $senderMetadata);
    }

    /**
     * Reads the "X-Tag" and "X-Metadata" headers, whatever the case of their names.
     *
     * A header that was understood is removed from the returned headers, one that was not stays as it is.
     *
     * @return array{list<string>, array<string, mixed>, array<string, mixed>} The tags, the metadata of the sender and the other headers
     */
    private function readHeaders(array $headers): array
    {
        $tags = [];
        $metadata = [];

        foreach ($headers as $name => $value) {
            if (!\is_string($name) || !\is_string($value)) {
                continue;
            }

            // Teneo returns a header as it was sent, and the line breaks of a folded header are not part of its value
            $value = preg_replace('/\r?\n(?=[ \t])/', '', $value);

            if (0 === strcasecmp($name, 'X-Tag')) {
                $tags = array_values(array_filter(array_map('trim', explode(',', $this->decodeHeader($value))), static fn (string $tag): bool => '' !== $tag));
                unset($headers[$name]);
            } elseif (0 === strcasecmp($name, 'X-Metadata') && \is_object($decoded = json_decode($value)) && \is_array($decoded = json_decode($value, true))) {
                $metadata = $decoded;
                unset($headers[$name]);
            }
        }

        return [$tags, $metadata, $headers];
    }

    /**
     * Decodes the encoded words (RFC 2047) of a header: Teneo returns a header as it was sent, and non-ASCII tags are sent as encoded words.
     */
    private function decodeHeader(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return $value;
        }

        // the white space between two encoded words is not part of the value
        $value = preg_replace('/\?=\s+=\?/', '?==?', $value);

        return preg_replace_callback('/=\?([^?\s]+)\?([bq])\?([^?\s]*)\?=/i', static function (array $match): string {
            $text = 'q' === strtolower($match[2]) ? quoted_printable_decode(str_replace('_', ' ', $match[3])) : base64_decode($match[3]);

            if (0 === strcasecmp('utf-8', $match[1])) {
                return $text;
            }

            try {
                return mb_convert_encoding($text, 'UTF-8', $match[1]);
            } catch (\ValueError) {
                return $match[0];
            }
        }, $value);
    }
}
