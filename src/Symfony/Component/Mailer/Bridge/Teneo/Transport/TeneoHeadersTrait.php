<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Transport;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Turns the tags and the metadata of a message into the two headers Teneo returns in its webhook events.
 *
 * @author Bram Van Daele <bram@teneo.be>
 *
 * @internal
 */
trait TeneoHeadersTrait
{
    /**
     * The longest value that keeps the "X-Tag" and the "X-Metadata" header on one line of 998 bytes; the relay itself keeps up to 1000 bytes of a header value.
     */
    private const MAX_HEADER_VALUE_LENGTH = 986;

    /**
     * Returns a copy of the message with one "X-Tag" and one "X-Metadata" header, or the message itself when it has no tag and no metadata.
     *
     * The message given by the application is never changed.
     */
    private function withTeneoHeaders(RawMessage $message): RawMessage
    {
        if (!$message instanceof Message) {
            return $message;
        }

        $tags = [];
        $metadata = [];
        $metadataNames = [];

        foreach ($message->getHeaders()->all() as $name => $header) {
            if ($header instanceof TagHeader) {
                $tags[] = $header->getValue();
            } elseif ($header instanceof MetadataHeader) {
                $metadata[$header->getKey()] = $header->getValue();
                $metadataNames[$name] = true;
            }
        }

        if (!$tags && !$metadata) {
            return $message;
        }

        $message = clone $message;
        $headers = $message->getHeaders();

        if ($tags) {
            foreach ($tags as $tag) {
                if (str_contains($tag, ',')) {
                    throw new TransportException(\sprintf('The Teneo tag "%s" cannot contain a comma, because the tags of a message are sent as a comma-separated list.', $tag));
                }
            }

            $headers->remove('X-Tag');
            $headers->addTextHeader('X-Tag', implode(',', $tags));

            // non-ASCII tags are sent as encoded words, which are longer than the tags themselves
            if (($length = \strlen($headers->get('X-Tag')->getBodyAsString())) > self::MAX_HEADER_VALUE_LENGTH) {
                throw new TransportException(\sprintf('The Teneo tags take %d bytes in the "X-Tag" header, the limit is %d bytes.', $length, self::MAX_HEADER_VALUE_LENGTH));
            }
        }

        if ($metadata) {
            try {
                // JSON_FORCE_OBJECT keeps numeric keys in an object, the default escaping keeps the value pure ASCII
                $value = json_encode($metadata, \JSON_FORCE_OBJECT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new TransportException('The Teneo metadata cannot be encoded as JSON: '.$e->getMessage(), 0, $e);
            }

            if (\strlen($value) > self::MAX_HEADER_VALUE_LENGTH) {
                throw new TransportException(\sprintf('The Teneo metadata is %d bytes as JSON, the limit is %d bytes.', \strlen($value), self::MAX_HEADER_VALUE_LENGTH));
            }

            foreach ($metadataNames as $name => $_) {
                $headers->remove($name);
            }
            $headers->addTextHeader('X-Metadata', $value);
        }

        return $message;
    }
}
