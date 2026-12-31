<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailjet\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mailer\Transport\RemoteTemplateTransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailjetApiTransport extends AbstractApiTransport implements RemoteTemplateTransportInterface
{
    private const HOST = 'api.mailjet.com';
    private const API_VERSION = '3.1';
    private const FORBIDDEN_HEADERS = [
        'date', 'x-csa-complaints', 'message-id', 'x-mj-statisticscontactslistid',
        'domainkey-status', 'received-spf', 'authentication-results', 'received',
        'from', 'sender', 'subject', 'to', 'cc', 'bcc', 'reply-to', 'return-path', 'delivered-to', 'dkim-signature',
        'x-feedback-id', 'x-mailjet-segmentation', 'list-id', 'x-mj-mid', 'x-mj-errormessage',
        'x-mailjet-debug', 'user-agent', 'x-mailer', 'x-mj-workflowid',
    ];
    private const HEADER_TO_MESSAGE = [
        'x-mj-templatelanguage' => ['TemplateLanguage', 'bool'],
        'x-mj-templateid' => ['TemplateID', 'int'],
        'x-mj-templateerrorreporting' => ['TemplateErrorReporting', 'templateerrorreporting'],
        'x-mj-templateerrordeliver' => ['TemplateErrorDeliver', 'bool'],
        'x-mj-vars' => ['Variables', 'json'],
        'x-mj-customid' => ['CustomID', 'string'],
        'x-mj-eventpayload' => ['EventPayload', 'string'],
        'x-mailjet-campaign' => ['CustomCampaign', 'string'],
        'x-mailjet-deduplicatecampaign' => ['DeduplicateCampaign', 'bool'],
        'x-mailjet-prio' => ['Priority', 'int'],
        'x-mailjet-trackclick' => ['TrackClicks', 'string'],
        'x-mailjet-trackopen' => ['TrackOpens', 'string'],
    ];

    public function __construct(
        private string $publicKey,
        #[\SensitiveParameter] private string $privateKey,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private bool $sandbox = false,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('mailjet+api://%s', $this->getEndpoint().($this->sandbox ? '?sandbox=true' : ''));
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $response = $this->client->request('POST', \sprintf('https://%s/v%s/send', $this->getEndpoint(), self::API_VERSION), [
            'headers' => [
                'Accept' => 'application/json',
            ],
            'auth_basic' => $this->publicKey.':'.$this->privateKey,
            'json' => $this->getPayload($email, $envelope),
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException(\sprintf('Unable to send an email: "%s" (code %d).', $response->getContent(false), $statusCode), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Mailjet server.', $response, 0, $e);
        }

        if (200 !== $statusCode || 'error' === ($result['Messages'][0]['Status'] ?? null)) {
            $errorDetails = $result['Messages'][0]['Errors'][0]['ErrorMessage'] ?? $response->getContent(false);

            throw new HttpTransportException(\sprintf('Unable to send an email: "%s" (code %d).', $errorDetails, $statusCode), $response);
        }

        // The response needs to contains a 'Messages' key that is an array
        if (!\array_key_exists('Messages', $result) || !\is_array($result['Messages']) || !$result['Messages']) {
            throw new HttpTransportException(\sprintf('Unable to send an email: "%s" malformed api response.', $response->getContent(false)), $response);
        }

        $sentMessage->setMessageId($result['Messages'][0]['To'][0]['MessageID'] ?? '');

        return $response;
    }

    private function getPayload(Email $email, Envelope $envelope): array
    {
        $html = $email->getHtmlBody();
        if (null !== $html && \is_resource($html)) {
            if (stream_get_meta_data($html)['seekable'] ?? false) {
                rewind($html);
            }
            $html = stream_get_contents($html);
        }
        [$attachments, $inlines, $html] = $this->prepareAttachments($email, $html);
        $template = $email instanceof RemoteTemplateEmail ? $email->getRemoteTemplate() : null;

        $message = [
            'From' => $this->formatAddress($envelope->getSender()),
            'To' => $this->formatAddresses($this->getRecipients($email, $envelope)),
        ];
        if (null === $template || null !== $email->getSubject()) {
            $message['Subject'] = $email->getSubject();
        }
        $message['Attachments'] = $attachments;
        $message['InlinedAttachments'] = $inlines;
        if ($emails = $email->getCc()) {
            $message['Cc'] = $this->formatAddresses($emails);
        }
        if ($emails = $email->getBcc()) {
            $message['Bcc'] = $this->formatAddresses($emails);
        }
        if ($emails = $email->getReplyTo()) {
            if (1 < $length = \count($emails)) {
                throw new TransportException(\sprintf('Mailjet\'s API only supports one Reply-To email, %d given.', $length));
            }
            $message['ReplyTo'] = $this->formatAddress($emails[0]);
        }
        if ('' !== ($email->getTextBody() ?? '')) {
            $message['TextPart'] = $email->getTextBody();
        }
        if ('' !== ($html ?? '')) {
            $message['HTMLPart'] = $html;
        }

        // resolve the generic header first, so a native x-mailjet-track* header always wins regardless of iteration order
        if ($tracking = TrackingHeader::fromHeaders($email->getHeaders())) {
            if (null !== $tracking->getOpens()) {
                $message['TrackOpens'] = $tracking->getOpens() ? 'enabled' : 'disabled';
            }
            if (null !== $tracking->getClicks()) {
                $message['TrackClicks'] = $tracking->getClicks() ? 'enabled' : 'disabled';
            }
        }

        foreach ($email->getHeaders()->all() as $headerName => $header) {
            if ($convertConf = self::HEADER_TO_MESSAGE[$headerName] ?? false) {
                if ('x-mj-templateid' === $headerName) {
                    trigger_deprecation('symfony/mailjet-mailer', '8.2', 'Using the "X-MJ-TemplateID" email header to select a Mailjet template is deprecated, use a "%s" instead.', RemoteTemplateEmail::class);
                }
                $message[$convertConf[0]] = $this->castCustomHeader($header->getBodyAsString(), $convertConf[1]);
                continue;
            }

            if (0 === strcasecmp($headerName, TrackingHeader::NAME)) {
                continue;
            }

            if (\in_array($headerName, self::FORBIDDEN_HEADERS, true)) {
                continue;
            }

            $message['Headers'][$header->getName()] = $header->getBodyAsString();
        }

        if (null !== $template) {
            if (!ctype_digit($template->getReference())) {
                throw new InvalidArgumentException(\sprintf('The Mailjet API expects a numeric template id, "%s" given.', $template->getReference()));
            }
            $message['TemplateID'] = (int) $template->getReference();
            $message['TemplateLanguage'] = true;
            if ($template->getVariables()) {
                $message['Variables'] = $template->getVariables();
            }
        }

        return [
            'Messages' => [$message],
            'SandBoxMode' => $this->sandbox,
        ];
    }

    private function formatAddresses(array $addresses): array
    {
        return \array_map($this->formatAddress(...), $addresses);
    }

    private function formatAddress(Address $address): array
    {
        return [
            'Email' => $address->getAddress(),
            'Name' => $address->getName(),
        ];
    }

    private function prepareAttachments(Email $email, ?string $html): array
    {
        $attachments = $inlines = [];
        foreach ($email->getAttachments() as $attachment) {
            $headers = $attachment->getPreparedHeaders();
            $filename = $headers->getHeaderParameter('Content-Disposition', 'filename');
            $formattedAttachment = [
                'ContentType' => $attachment->getMediaType().'/'.$attachment->getMediaSubtype(),
                'Filename' => $filename,
                'Base64Content' => base64_encode($attachment->getBody()),
            ];
            if ('inline' === $headers->getHeaderBody('Content-Disposition')) {
                $formattedAttachment['ContentID'] = $attachment->hasContentId() ? $attachment->getContentId() : $filename;
                $inlines[] = $formattedAttachment;
            } else {
                $attachments[] = $formattedAttachment;
            }
        }

        return [$attachments, $inlines, $html];
    }

    private function getEndpoint(): ?string
    {
        return ($this->host ?: self::HOST).($this->port ? ':'.$this->port : '');
    }

    private function castCustomHeader(string $value, string $type): mixed
    {
        return match ($type) {
            'bool' => filter_var($value, \FILTER_VALIDATE_BOOL),
            'int' => (int) $value,
            'json' => json_decode($value, true, 512, \JSON_THROW_ON_ERROR),
            'string' => $value,

            // The API transport supports a richer address format than the SMTP relay. Use a special case to support both with BC.
            'templateerrorreporting' => false !== filter_var($value, \FILTER_VALIDATE_EMAIL) ? ['Email' => $value, 'Name' => ''] : $this->castCustomHeader($value, 'json'),
        };
    }
}
