<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sequenzy\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends emails through the Sequenzy transactional email API.
 *
 * @see https://docs.sequenzy.com/api-reference/transactional/send
 *
 * @author Nicolay <nikpolale@gmail.com>
 */
final class SequenzyApiTransport extends AbstractApiTransport
{
    private const HOST = 'api.sequenzy.com';

    /**
     * Headers that the payload already carries or that Symfony/Sequenzy manage directly.
     */
    private const PAYLOAD_HEADERS = [
        'from', 'sender', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'date', 'message-id', 'return-path',
        'mime-version', 'x-track',
    ];

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('sequenzy+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $response = $this->client->request('POST', 'https://'.$this->getEndpoint().'/api/v1/transactional/send', [
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$this->apiKey,
            ],
            'json' => $this->getPayload($email, $envelope),
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (code %d).', $response->getStatusCode()), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Sequenzy server.', $response, 0, $e);
        }

        if (200 !== $statusCode && 201 !== $statusCode) {
            throw new HttpTransportException('Unable to send an email: '.$this->getErrorMessage($result, $response).\sprintf(' (code %d).', $statusCode), $response);
        }

        if (true !== ($result['success'] ?? null) || !\is_string($result['emailSendId'] ?? null) || '' === $result['emailSendId']) {
            throw new HttpTransportException('Unable to send an email: '.$this->getErrorMessage($result, $response).\sprintf(' (code %d).', $statusCode), $response);
        }

        $sentMessage->setMessageId($result['emailSendId']);

        return $response;
    }

    private function getPayload(Email $email, Envelope $envelope): array
    {
        $payload = [
            'from' => $envelope->getSender()->toString(),
            'to' => $this->formatRecipientAddresses($this->getRecipients($email, $envelope)),
        ];

        if ($cc = $email->getCc()) {
            $payload['cc'] = $this->formatRecipientAddresses($cc);
        }

        if ($bcc = $email->getBcc()) {
            $payload['bcc'] = $this->formatRecipientAddresses($bcc);
        }

        if ($replyTo = $email->getReplyTo()) {
            $payload['replyTo'] = $replyTo[0]->toString();
        }

        if (null !== $email->getSubject()) {
            $payload['subject'] = $email->getSubject();
        }

        $html = $this->bodyToString($email->getHtmlBody());
        $text = $this->bodyToString($email->getTextBody());

        if (null !== $html && '' !== $html) {
            $payload['body'] = $html;
        } elseif (null !== $text && '' !== $text) {
            $payload['body'] = '<pre>'.htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8').'</pre>';
        }

        if ($attachments = $this->prepareAttachments($email, $html)) {
            $payload['attachments'] = $attachments;
        }

        if ($tracking = TrackingHeader::fromHeaders($email->getHeaders())) {
            $trackingSettings = [];
            if (null !== $tracking->getOpens()) {
                $trackingSettings['openTracking'] = $tracking->getOpens();
            }
            if (null !== $tracking->getClicks()) {
                $trackingSettings['clickTracking'] = $tracking->getClicks();
            }
            if ($trackingSettings) {
                $payload['trackingSettings'] = $trackingSettings;
            }
        }

        $headers = [];
        foreach ($email->getHeaders()->all() as $name => $header) {
            if (\in_array($name, self::PAYLOAD_HEADERS, true) || str_starts_with($name, 'content-')) {
                continue;
            }

            $headers[$header->getName()] = str_replace("\r\n", '', $header->getBodyAsString());
        }

        if ($headers) {
            $payload['headers'] = $headers;
        }

        return $payload;
    }

    /**
     * @param Address[] $addresses
     *
     * @return list<string>
     */
    private function formatRecipientAddresses(array $addresses): array
    {
        return array_values(array_map(static fn (Address $address): string => $address->getEncodedAddress(), $addresses));
    }

    /**
     * @return list<array{filename: string, content: string, contentType: string, contentId?: string}>
     */
    private function prepareAttachments(Email $email, ?string $html): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $headers = $attachment->getPreparedHeaders();
            $filename = $attachment->getName() ?? 'attachment';
            $part = [
                'filename' => $filename,
                'content' => base64_encode($attachment->getBody()),
                'contentType' => $headers->get('Content-Type')->getBody(),
            ];

            // A part that the HTML refers to is inline. Symfony marks it as inline only when it builds the MIME body.
            $referenced = null === $html ? null : $this->getReferencedCid($attachment, $html);

            if (null !== $referenced || 'inline' === $headers->getHeaderBody('Content-Disposition')) {
                $part['contentId'] = $referenced ?? ($attachment->hasContentId() ? $attachment->getContentId() : $filename);
            }

            $attachments[] = $part;
        }

        return $attachments;
    }

    /**
     * Returns the reference the HTML uses for the part: its name or its content id.
     *
     * The HTML is sent as is, so the API must get the same reference. A content id generated by Symfony would break it, because Symfony only rewrites the HTML of the MIME body.
     * As in Symfony, "cid:" is matched in any case and the reference exactly.
     */
    private function getReferencedCid(DataPart $part, string $html): ?string
    {
        foreach ([$part->getName(), $part->hasContentId() ? $part->getContentId() : null] as $reference) {
            if (null !== $reference && 1 === preg_match('/\b(?i:cid:)'.preg_quote($reference, '/').'(?=[\s"\'>]|$)/', $html)) {
                return $reference;
            }
        }

        return null;
    }

    /**
     * Mail bodies may be streams, which the JSON encoding cannot take.
     *
     * @param resource|string|null $body
     */
    private function bodyToString(mixed $body): ?string
    {
        if (!\is_resource($body)) {
            return $body;
        }

        if (stream_get_meta_data($body)['seekable']) {
            rewind($body);
        }

        $contents = stream_get_contents($body);

        return false === $contents ? '' : $contents;
    }

    private function getErrorMessage(array $result, ResponseInterface $response): string
    {
        if (\is_string($result['error'] ?? null) && '' !== $result['error']) {
            if (\is_string($result['code'] ?? null) && '' !== $result['code']) {
                return \sprintf('%s [%s]', $result['error'], $result['code']);
            }

            return $result['error'];
        }

        return $response->getContent(false);
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: self::HOST).($this->port ? ':'.$this->port : '');
    }
}
