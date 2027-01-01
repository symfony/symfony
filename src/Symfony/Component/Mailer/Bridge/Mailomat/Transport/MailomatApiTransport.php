<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailomat\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class MailomatApiTransport extends AbstractApiTransport
{
    private const HOST = 'api.mailomat.swiss';
    private const HEADERS_TO_BYPASS = ['from', 'sender', 'return-path', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'date', 'mime-version', 'content-type', 'content-transfer-encoding', 'x-csa-complaints'];

    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('mailomat+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $response = $this->client->request('POST', \sprintf('https://%s/message', $this->getEndpoint()), [
            'auth_bearer' => $this->key,
            'json' => $this->getPayload($email, $envelope),
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Mailomat server.', $response, 0, $e);
        } catch (DecodingExceptionInterface $e) {
            throw new HttpTransportException(\sprintf('Unable to send an email: %s (code %d).', $response->getContent(false), $statusCode), $response, 0, $e);
        }

        if (202 !== $statusCode) {
            if (!\is_array($result['violations'] ?? null)) {
                throw new HttpTransportException(\sprintf('Unable to send an email: %s (code %d).', $response->getContent(false), $statusCode), $response);
            }

            $violations = \array_map(static fn (array $violation) => ($violation['propertyPath'] ? '('.$violation['propertyPath'].') ' : '').$violation['message'], $result['violations']);

            throw new HttpTransportException(\sprintf('Unable to send an email: %s (code %d).', implode('; ', $violations), $statusCode), $response);
        }

        if (isset($result['messageUuid'])) {
            $sentMessage->setMessageId($result['messageUuid']);
        }

        return $response;
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: self::HOST).($this->port ? ':'.$this->port : '');
    }

    private function getPayload(Email $email, Envelope $envelope): array
    {
        $payload = [
            'from' => $this->addressToPayload($envelope->getSender()),
            'to' => \array_map([$this, 'addressToPayload'], $this->getRecipients($email, $envelope)),
            'subject' => $email->getSubject(),
            'text' => $email->getTextBody(),
            'html' => $email->getHtmlBody(),
            'attachments' => $this->getAttachments($email),
        ];

        if ($email->getCc()) {
            $payload['cc'] = \array_map([$this, 'addressToPayload'], $email->getCc());
        }

        if ($email->getBcc()) {
            $payload['bcc'] = \array_map([$this, 'addressToPayload'], $email->getBcc());
        }

        if ($email->getReplyTo()) {
            $payload['replyTo'] = \array_map([$this, 'addressToPayload'], $email->getReplyTo());
        }

        foreach ($email->getHeaders()->all() as $name => $header) {
            if (\in_array($name, self::HEADERS_TO_BYPASS, true) || str_starts_with($name, 'x-mom-')) {
                continue;
            }

            // the API doesn't accept empty values
            if ('' !== $value = str_replace("\r\n", '', $header->getBodyAsString())) {
                $payload['headers'][] = [
                    'name' => $header->getName(),
                    'value' => $value,
                ];
            }
        }

        return $payload;
    }

    private function addressToPayload(Address $address): array
    {
        $payload = [
            'email' => $address->getAddress(),
        ];

        if ('' !== $address->getName()) {
            $payload['name'] = $address->getName();
        }

        return $payload;
    }

    private function getAttachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $headers = $attachment->getPreparedHeaders();
            $filename = $headers->getHeaderParameter('Content-Disposition', 'filename');
            $disposition = $headers->getHeaderBody('Content-Disposition');

            $att = [
                'filename' => $filename,
                'contentBase64' => base64_encode($attachment->getBody()),
                'contentType' => $headers->get('Content-Type')->getBody(),
            ];

            if ('inline' === $disposition) {
                $att['ContentID'] = 'cid:'.($attachment->hasContentId() ? $attachment->getContentId() : $filename);
            }

            $attachments[] = $att;
        }

        return $attachments;
    }
}
