<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Wayvz;

use Symfony\Component\Notifier\Exception\InvalidArgumentException;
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
 * @author WAYVZ <hfares@wayvzgroup.com>
 */
final class WayvzTransport extends AbstractTransport
{
    protected const HOST = 'api.wayvzgroup.com';

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $from,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('wayvz://%s?from=%s', $this->getEndpoint(), $this->from);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof SmsMessage;
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof SmsMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, SmsMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof WayvzOptions) {
            throw new UnsupportedOptionsException(__CLASS__, WayvzOptions::class, $options);
        }

        $from = trim($message->getFrom() ?: $this->from);

        // A sender ID is a number of up to 15 digits, or up to 11 printable ASCII
        // characters (letters, digits, spaces and punctuation), as the API accepts
        if (!preg_match('/^(?:\+?[0-9]{1,15}|[\x20-\x7E]{1,11})$/', $from)) {
            throw new InvalidArgumentException(\sprintf('The "From" value "%s" is not a valid WAYVZ sender ID: use up to 11 letters, digits, spaces or punctuation, or a number of up to 15 digits.', $from));
        }

        // Numbers are sent in international format, digits only
        $to = preg_replace('/\D+/', '', $message->getPhone());

        $options = $options?->toArray() ?? [];
        $destination = ['to' => $to];
        if (isset($options['clientReference'])) {
            $destination['clientReference'] = $options['clientReference'];
        }

        $outbound = [
            'sender' => $from,
            'destinations' => [$destination],
            'content' => ['text' => $message->getSubject()],
        ];
        if (isset($options['callbackData'])) {
            $outbound['callbackData'] = $options['callbackData'];
        }
        if (isset($options['notifyUrl'])) {
            $outbound['notifyUrl'] = $options['notifyUrl'];
        }

        $endpoint = \sprintf('%s://%s/v1/messages', $this->getHttpScheme(), $this->getEndpoint());
        $response = $this->client->request('POST', $endpoint, [
            'auth_bearer' => $this->apiKey,
            'headers' => [
                'Accept' => 'application/json',
            ],
            'json' => [
                'messages' => [$outbound],
                'options' => ['type' => $options['type'] ?? 'transactional'],
            ],
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote WAYVZ server.', $response, 0, $e);
        }

        try {
            $content = $response->toArray(false);
        } catch (DecodingExceptionInterface $e) {
            $content = [];
        }

        if (!\in_array($statusCode, [200, 201, 202], true)) {
            $reason = $content['error']['message'] ?? $response->getContent(false);

            throw new TransportException('Unable to send the SMS: '.($reason ?: 'unknown reason (HTTP '.$statusCode.').'), $response);
        }

        $result = $content['messages'][0] ?? [];

        if ('REJECTED' === ($result['status']['groupName'] ?? null)) {
            $reason = $result['error']['description'] ?? $result['status']['description'] ?? 'the number was rejected';

            throw new TransportException('Unable to send the SMS: '.$reason, $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        if (isset($result['messageId'])) {
            $sentMessage->setMessageId($result['messageId']);
        }

        return $sentMessage;
    }
}
