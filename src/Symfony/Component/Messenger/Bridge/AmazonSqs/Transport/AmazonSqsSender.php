<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\AmazonSqs\Transport;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Sender\BatchSenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class AmazonSqsSender implements BatchSenderInterface
{
    public function __construct(
        private Connection $connection,
        private SerializerInterface $serializer,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function send(Envelope $envelope): Envelope
    {
        $message = $this->getMessage($envelope);

        try {
            $this->connection->send(...$message);
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        return $envelope;
    }

    public function sendBatch(array $envelopes): array
    {
        $messages = array_map($this->getMessage(...), $envelopes);

        try {
            $exceptions = $this->connection->sendBatch($messages);
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        if ($exceptions) {
            throw new BatchSendFailedException(array_diff_key($envelopes, $exceptions), $exceptions);
        }

        return $envelopes;
    }

    /**
     * @return array{string, array, ?int, ?string, ?string, ?string} The arguments of Connection::send()
     */
    private function getMessage(Envelope $envelope): array
    {
        $encodedMessage = $this->serializer->encode($envelope);
        $encodedMessage = $this->complyWithAmazonSqsRequirements($encodedMessage);

        /** @var DelayStamp|null $delayStamp */
        $delayStamp = $envelope->last(DelayStamp::class);
        $delay = null !== $delayStamp ? (int) ceil($delayStamp->getDelay() / 1000) : null;

        $messageGroupId = null;
        $messageDeduplicationId = null;

        /** @var AmazonSqsFifoStamp|null $amazonSqsFifoStamp */
        $amazonSqsFifoStamp = $envelope->last(AmazonSqsFifoStamp::class);
        if (null !== $amazonSqsFifoStamp) {
            $messageGroupId = $amazonSqsFifoStamp->getMessageGroupId();
            $messageDeduplicationId = $amazonSqsFifoStamp->getMessageDeduplicationId();
            if (null !== $messageDeduplicationId && 0 < $retryCount = RedeliveryStamp::getRetryCountFromEnvelope($envelope)) {
                // SQS still remembers the original ID after the message has been received and deleted.
                $messageDeduplicationId = hash('sha256', $messageDeduplicationId.':'.$retryCount);
            }
        }

        $amazonSqsFairQueueStamp = $envelope->last(AmazonSqsFairQueueStamp::class);
        if (null !== $amazonSqsFairQueueStamp) {
            if (null === $amazonSqsFifoStamp) {
                $messageGroupId = $amazonSqsFairQueueStamp->getMessageGroupId();
            } else {
                $this->logger?->debug('Ignoring the "{fair_stamp}" of message "{class}": a "{fifo_stamp}" is also present and takes precedence.', [
                    'fair_stamp' => AmazonSqsFairQueueStamp::class,
                    'fifo_stamp' => AmazonSqsFifoStamp::class,
                    'class' => $envelope->getMessage()::class,
                ]);
            }
        }

        /** @var AmazonSqsXrayTraceHeaderStamp|null $amazonSqsXrayTraceHeaderStamp */
        $amazonSqsXrayTraceHeaderStamp = $envelope->last(AmazonSqsXrayTraceHeaderStamp::class);

        return [$encodedMessage['body'], $encodedMessage['headers'] ?? [], $delay, $messageGroupId, $messageDeduplicationId, $amazonSqsXrayTraceHeaderStamp?->getTraceId()];
    }

    /**
     * @see https://docs.aws.amazon.com/AWSSimpleQueueService/latest/APIReference/API_SendMessage.html
     *
     * @param array{body: string, headers?: array<string>} $encodedMessage
     *
     * @return array{body: string, headers?: array<string>}
     */
    private function complyWithAmazonSqsRequirements(array $encodedMessage): array
    {
        if (preg_match('/[^\x20-\x{D7FF}\xA\xD\x9\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $encodedMessage['body'])) {
            $encodedMessage['body'] = base64_encode($encodedMessage['body']);
        }

        return $encodedMessage;
    }
}
