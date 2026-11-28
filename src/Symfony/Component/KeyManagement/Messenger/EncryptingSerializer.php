<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Messenger;

use Symfony\Component\KeyManagement\Envelope as EncryptedEnvelope;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Encrypts what another Messenger serializer encodes, so that a transport holds ciphertext only.
 *
 * The body and the headers written by the inner serializer are encrypted together, so the message and every stamp are encrypted, including the error details of a failed message.
 * The transport gets the encrypted envelope as a base64 body, and two headers in clear: the name of the bus and the retry count.
 * A message that cannot be decrypted is retried and sent to the failure transport like any other, on its own bus: these headers are all that the worker can read of it then.
 * Once the message is decrypted, the bus header must name the bus of the encrypted envelope.
 * The body alone is enough to decode a message, for the transports that drop headers.
 *
 * Transports take the delay, the AMQP routing key and the SQS group and deduplication ids from the stamps of the envelope rather than from the encoded headers, so these stay visible to them.
 *
 * `$key` is the master key or the scope of the encrypter, as {@see EnvelopeEncrypterInterface} describes.
 * It is authenticated with the envelope, so that a message encrypted for another key or scope, or a value encrypted under the same key for another use, is refused.
 * A message that is not encrypted is refused too.
 * Decrypting authenticates the writer only as far as the encrypter does, as the README of the component describes: set the `sign` option of the transport when that is not enough.
 *
 * Use it on every transport that can hold the message, including its failure transport and its outbox.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @experimental
 */
final class EncryptingSerializer implements SerializerInterface
{
    /**
     * Tells this context from anything else authenticated under the same key.
     */
    private const string CONTEXT_LABEL = 'symfony/key-management/messenger/v1';

    private const string BUS_HEADER = 'X-Symfony-Key-Management-Bus';
    private const string RETRY_COUNT_HEADER = 'X-Symfony-Key-Management-Retry-Count';

    private readonly string $context;

    /**
     * @throws InvalidArgumentException If the key exceeds 65535 bytes
     */
    public function __construct(
        private readonly SerializerInterface $inner,
        private readonly EnvelopeEncrypterInterface&EnvelopeDecrypterInterface $envelopes,
        private readonly string $key,
    ) {
        if (0xFFFF < $length = \strlen($key)) {
            throw new InvalidArgumentException(\sprintf('The key of an encrypting serializer is at most 65535 bytes long, %d given.', $length));
        }

        $this->context = self::CONTEXT_LABEL.pack('n', $length).$key;
    }

    /**
     * @throws KeyNotFoundException If the key is unknown to the KMS
     * @throws RuntimeException     On any other failure of the KMS
     */
    public function encode(Envelope $envelope): array
    {
        $headers = [];
        if ($busNameStamp = $envelope->last(BusNameStamp::class)) {
            $headers[self::BUS_HEADER] = $busNameStamp->getBusName();
        }
        if ($redeliveryStamp = $envelope->last(RedeliveryStamp::class)) {
            $headers[self::RETRY_COUNT_HEADER] = (string) $redeliveryStamp->getRetryCount();
        }

        $failure = null;
        if (($message = $envelope->getMessage()) instanceof MessageDecodingFailedException) {
            // the envelope that a failure carries is decoded later by the serializer of its own transport, so it is kept as is and the inner serializer encodes the stamps only
            $failure = ['encodedEnvelope' => $message->encodedEnvelope, 'message' => $message->getMessage(), 'code' => $message->getCode(), 'base64' => false];
            $envelope = new Envelope(new MessageDecodingFailedException($message->getMessage(), $message->getCode()), array_merge(...array_values($envelope->all())));

            // a body in base64, as this class writes, is kept as bytes: a message that cannot be decrypted would otherwise grow by a third each time it is sent again
            if (\is_string($body = $message->encodedEnvelope['body'] ?? null) && false !== ($bytes = base64_decode($body, true)) && base64_encode($bytes) === $body) {
                $failure['encodedEnvelope']['body'] = $bytes;
                $failure['base64'] = true;
            }
        }

        $encodedEnvelope = $this->inner->encode($envelope);
        $plaintext = serialize([
            'body' => $encodedEnvelope['body'],
            'headers' => $encodedEnvelope['headers'] ?? [],
            'failure' => $failure,
        ]);

        return [
            'body' => base64_encode($this->envelopes->encrypt($this->key, $plaintext, $this->context)),
            'headers' => $headers,
        ];
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $headers = \is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : [];

        try {
            [$decryptedEnvelope, $failure] = $this->decrypt($encodedEnvelope['body'] ?? null);
        } catch (\Throwable $e) {
            return self::withClearStamps(MessageDecodingFailedException::wrap($encodedEnvelope, 'Could not decrypt the message: '.$e->getMessage(), (int) $e->getCode(), $e), $headers);
        }

        if (isset($encodedEnvelope['extra'])) {
            $decryptedEnvelope['extra'] = $encodedEnvelope['extra'];
        }

        $envelope = $this->inner->decode($decryptedEnvelope);
        $stamps = array_merge(...array_values($envelope->all()));

        if (null !== $failure) {
            $failure = MessageDecodingFailedException::wrap($failure['encodedEnvelope'], $failure['message'], $failure['code'])->with(...$stamps);

            // a message that could not be decrypted is sent again inside a failure each time, and DecodeFailedMessageMiddleware decodes a single level of them
            if (($decoded = $this->decode($failure->getMessage()->encodedEnvelope))->getMessage() instanceof MessageDecodingFailedException) {
                return $failure;
            }

            // the stamps of the failure replace the decoded ones of the same class, as DecodeFailedMessageMiddleware does
            return new Envelope($decoded->getMessage(), array_merge(...array_values($failure->all() + $decoded->all())));
        }

        if (($message = $envelope->getMessage()) instanceof MessageDecodingFailedException) {
            // the failure is decoded again later, so it must carry the encrypted envelope rather than its plaintext
            return self::withClearStamps(MessageDecodingFailedException::wrap($encodedEnvelope, $message->getMessage(), $message->getCode(), $message->getPrevious())->with(...$stamps), $headers);
        }

        if (\is_string($busName = $headers[self::BUS_HEADER] ?? null) && $busName !== $envelope->last(BusNameStamp::class)?->getBusName()) {
            return MessageDecodingFailedException::wrap($encodedEnvelope, 'The bus header of the message is not the bus of its encrypted envelope.');
        }

        return $envelope;
    }

    /**
     * @return array{array{body: string, headers: array<string, string>}, array{encodedEnvelope: array<string, mixed>, message: string, code: int, base64: bool}|null}
     *
     * @throws InvalidArgumentException If the body is not an envelope encrypted for this key
     * @throws \Throwable               If the envelope cannot be decrypted
     */
    private function decrypt(mixed $body): array
    {
        if (!\is_string($body) || false === $bytes = base64_decode($body, true)) {
            throw new InvalidArgumentException('The body is not an encrypted envelope.');
        }

        $data = unserialize($this->envelopes->decrypt(EncryptedEnvelope::fromBytes($bytes), $this->context), ['allowed_classes' => false]);

        if (!\is_array($data) || !\is_string($data['body'] ?? null) || !\is_array($data['headers'] ?? null)) {
            throw new InvalidArgumentException('The encrypted envelope does not hold an encoded envelope.');
        }

        if (null !== $failure = $data['failure'] ?? null) {
            if (!\is_array($failure['encodedEnvelope'] ?? null) || !\is_string($failure['message'] ?? null) || !\is_int($failure['code'] ?? null) || !\is_bool($base64 = $failure['base64'] ?? null) || ($base64 && !\is_string($failure['encodedEnvelope']['body'] ?? null))) {
                throw new InvalidArgumentException('The encrypted envelope does not hold a valid decoding failure.');
            }

            if ($base64) {
                $failure['encodedEnvelope']['body'] = base64_encode($failure['encodedEnvelope']['body']);
            }
        }

        return [['body' => $data['body'], 'headers' => $data['headers']], $failure];
    }

    /**
     * Gives a failure that carries this encoded envelope the bus and the retry count of its headers, when nothing decrypted gave them.
     *
     * Nothing authenticates these headers here, but decoding this envelope again checks the bus header.
     */
    private static function withClearStamps(Envelope $failure, array $headers): Envelope
    {
        if (!$failure->last(BusNameStamp::class) && \is_string($busName = $headers[self::BUS_HEADER] ?? null)) {
            $failure = $failure->with(new BusNameStamp($busName));
        }

        if (!$failure->last(RedeliveryStamp::class) && \is_int($retryCount = filter_var($headers[self::RETRY_COUNT_HEADER] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]))) {
            $failure = $failure->with(new RedeliveryStamp($retryCount));
        }

        return $failure;
    }
}
