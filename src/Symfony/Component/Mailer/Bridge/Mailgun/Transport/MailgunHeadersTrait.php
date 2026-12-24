<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailgun\Transport;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * @author Kevin Bond <kevinbond@gmail.com>
 */
trait MailgunHeadersTrait
{
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Message) {
            $message = clone $message;
            $this->addMailgunHeaders($message);
        }

        return parent::send($message, $envelope);
    }

    protected function addTrackingHeaders(Headers $headers): void
    {
        if ($tracking = TrackingHeader::fromHeaders($headers)) {
            // an explicit X-Mailgun-Track-* header wins over the generic one
            if (null !== $tracking->getOpens() && !$headers->has('X-Mailgun-Track-Opens')) {
                $headers->addTextHeader('X-Mailgun-Track-Opens', $tracking->getOpens() ? 'yes' : 'no');
            }
            if (null !== $tracking->getClicks() && !$headers->has('X-Mailgun-Track-Clicks')) {
                $headers->addTextHeader('X-Mailgun-Track-Clicks', $tracking->getClicks() ? 'yes' : 'no');
            }
            $headers->remove(TrackingHeader::NAME);
        }
    }

    private function addMailgunHeaders(Message $message): void
    {
        $headers = $message->getHeaders();
        $metadata = [];

        foreach ($headers->all() as $name => $header) {
            if ($header instanceof TagHeader) {
                $headers->addTextHeader('X-Mailgun-Tag', $header->getValue());
                $headers->remove($name);
            } elseif ($header instanceof MetadataHeader) {
                $metadata[$header->getKey()] = $header->getValue();
                $headers->remove($name);
            }
        }

        if ($metadata) {
            $headers->addTextHeader('X-Mailgun-Variables', json_encode($metadata));
        }
    }
}
