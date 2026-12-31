<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Tests\Fixtures\Messenger;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Fails to decode a DummyMessage until it is fixed, as a serializer does when the class of a message was renamed.
 */
final class FailingSerializer implements SerializerInterface
{
    public bool $fixed = false;

    public function __construct(
        private readonly SerializerInterface $inner,
    ) {
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $envelope = $this->inner->decode($encodedEnvelope);

        if ($this->fixed || !$envelope->getMessage() instanceof DummyMessage) {
            return $envelope;
        }

        return MessageDecodingFailedException::wrap($encodedEnvelope, 'Could not decode the message.')->with(...array_merge(...array_values($envelope->all())));
    }
}
