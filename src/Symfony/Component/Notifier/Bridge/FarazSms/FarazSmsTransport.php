<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\FarazSms;

use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @see https://docs.farazsms.com
 */
final class FarazSmsTransport extends AbstractTransport
{
    protected const HOST = 'api.farazsms.com';

    public function __construct(
        #[\SensitiveParameter] private string $apiKey,
        private string $from,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('farazsms://%s?from=%s', $this->getEndpoint(), urlencode($this->from));
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof SmsMessage && (null === $message->getOptions() || $message->getOptions() instanceof FarazSmsOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof SmsMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, SmsMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof FarazSmsOptions) {
            throw new UnsupportedOptionsException(__CLASS__, FarazSmsOptions::class, $options);
        }

        $options = $options?->toArray() ?? [];
        $recipient = $this->normalizePhone($message->getPhone());
        $body = [
            'line_number' => $message->getFrom() ?: $this->from,
            'number_format' => 'english',
        ];

        if (isset($options['code'])) {
            $path = '/ws/v1/sms/pattern';
            $body += [
                'code' => $options['code'],
                'attributes' => $options['attributes'] ?? [],
                'recipient' => $recipient,
            ];
        } else {
            $path = '/ws/v1/sms/simple';
            $body += [
                'text' => $message->getSubject(),
                'recipients' => [$recipient],
            ];
        }

        $endpoint = \sprintf('%s://%s%s', $this->getHttpScheme(), $this->getEndpoint(), $path);
        $response = $this->client->request('POST', $endpoint, [
            'headers' => [
                'Api-Key' => $this->apiKey,
                'Accept' => 'application/json',
            ],
            'json' => $body,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote Faraz SMS server.', $response, 0, $e);
        }

        try {
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            $result = [];
        }

        if (200 !== $statusCode || 'success' !== ($result['status'] ?? null)) {
            throw new TransportException(\sprintf('Unable to send the SMS: "%s" (%d).', ($result['message'] ?? '') ?: $response->getContent(false), $statusCode), $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);

        if (isset($result['data']['id'])) {
            $sentMessage->setMessageId((string) $result['data']['id']);
        }

        return $sentMessage;
    }

    /**
     * Converts numbers from Iran to the local format, the only one that the API accepts.
     */
    private function normalizePhone(string $phone): string
    {
        return preg_replace('/^(?:\+|00)?98(?=9\d{9}$)/', '0', preg_replace('/\s++/', '', $phone));
    }
}
