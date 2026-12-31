<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sendgrid\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Bridge\Sendgrid\Header\SuppressionGroupHeader;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mailer\Transport\RemoteTemplateTransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\DateHeader;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Kevin Verschaeve
 */
class SendgridApiTransport extends AbstractApiTransport implements RemoteTemplateTransportInterface
{
    private const HOST = 'api.%region_dot%sendgrid.com';

    public function __construct(
        #[\SensitiveParameter] private string $key,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private ?string $region = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('sendgrid+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $response = $this->client->request('POST', 'https://'.$this->getEndpoint().'/v3/mail/send', [
            'json' => $this->getPayload($email, $envelope),
            'auth_bearer' => $this->key,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Sendgrid server.', $response, 0, $e);
        }

        if (202 !== $statusCode) {
            try {
                $result = $response->toArray(false);
                $message = \is_array($result['errors'] ?? null) ? implode('; ', array_column($result['errors'], 'message')) : $response->getContent(false);

                throw new HttpTransportException('Unable to send an email: '.$message.\sprintf(' (code %d).', $statusCode), $response);
            } catch (DecodingExceptionInterface $e) {
                throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (code %d).', $statusCode), $response, 0, $e);
            }
        }

        $sentMessage->setMessageId($response->getHeaders(false)['x-message-id'][0]);

        return $response;
    }

    private function getPayload(Email $email, Envelope $envelope): array
    {
        $addressStringifier = static function (Address $address) {
            $stringified = ['email' => $address->getAddress()];

            if ('' !== $address->getName()) {
                $stringified['name'] = $address->getName();
            }

            return $stringified;
        };

        $template = $email instanceof RemoteTemplateEmail ? $email->getRemoteTemplate() : null;

        $payload = [
            'personalizations' => [],
            'from' => $addressStringifier($envelope->getSender()),
        ];

        if (null !== $template) {
            $payload['template_id'] = $template->getReference();
        } else {
            $payload['content'] = $this->getContent($email);
        }

        if ($email->getAttachments()) {
            $payload['attachments'] = $this->getAttachments($email);
        }

        $personalization = [
            'to' => \array_map($addressStringifier, $this->getRecipients($email, $envelope)),
        ];
        if (null === $template || null !== $email->getSubject()) {
            $personalization['subject'] = $email->getSubject();
        }
        if (null !== $template && $template->getVariables()) {
            $personalization['dynamic_template_data'] = $template->getVariables();
        }
        if ($emails = \array_map($addressStringifier, $email->getCc())) {
            $personalization['cc'] = $emails;
        }
        if ($emails = \array_map($addressStringifier, $email->getBcc())) {
            $personalization['bcc'] = $emails;
        }
        $emails = [];
        foreach ($email->getReplyTo() as $address) {
            $emails[$address->getAddress()] ??= $addressStringifier($address);
        }
        if (1 === \count($emails)) {
            $payload['reply_to'] = reset($emails);
        } elseif ($emails) {
            // SendGrid does not accept "reply_to" and "reply_to_list" together, and the items of the list must be unique
            $payload['reply_to_list'] = array_values($emails);
        }

        $customArguments = [];
        $categories = [];

        if ($tracking = TrackingHeader::fromHeaders($email->getHeaders())) {
            if (null !== $tracking->getOpens()) {
                $payload['tracking_settings']['open_tracking'] = ['enable' => $tracking->getOpens()];
            }
            if (null !== $tracking->getClicks()) {
                $payload['tracking_settings']['click_tracking'] = ['enable' => $tracking->getClicks(), 'enable_text' => $tracking->getClicks()];
            }
        }

        foreach ($email->getHeaders()->all() as $name => $header) {
            // these headers can't be overwritten according to Sendgrid docs
            // see https://sendgrid.api-docs.io/v3.0/mail-send/mail-send-errors#-Headers-Errors
            if (\in_array($name, ['x-sg-id', 'x-sg-eid', 'received', 'dkim-signature', 'content-transfer-encoding', 'from', 'to', 'cc', 'bcc', 'subject', 'content-type', 'reply-to', 'x-track'], true)) {
                continue;
            }

            if ('send-at' === $name) {
                if (!$header instanceof DateHeader) {
                    throw new TransportException(\sprintf('The "Send-At" header must be a "%s" instance.', DateHeader::class));
                }
                $payload['send_at'] = $header->getDateTime()->getTimestamp();
            } elseif ($header instanceof TagHeader) {
                if (10 === \count($categories)) {
                    throw new TransportException(\sprintf('Too many "%s" instances present in the email headers. Sendgrid does not accept more than 10 categories on an email.', TagHeader::class));
                }
                $categories[] = mb_substr($header->getValue(), 0, 255);
            } elseif ($header instanceof MetadataHeader) {
                $customArguments[$header->getKey()] = $header->getValue();
            } elseif ($header instanceof SuppressionGroupHeader) {
                $payload['asm'] = [
                    'group_id' => $header->getGroupId(),
                ];
                if ($groupsToDisplay = $header->getGroupsToDisplay()) {
                    $payload['asm']['groups_to_display'] = $groupsToDisplay;
                }
            } else {
                $payload['headers'][$header->getName()] = $header->getBodyAsString();
            }
        }

        if ($categories) {
            $payload['categories'] = $categories;
        }

        if ($customArguments) {
            $personalization['custom_args'] = $customArguments;
        }

        $payload['personalizations'][] = $personalization;

        return $payload;
    }

    private function getContent(Email $email): array
    {
        $content = [];
        if (null !== $text = $email->getTextBody()) {
            $content[] = ['type' => 'text/plain', 'value' => $text];
        }
        if (null !== $html = $email->getHtmlBody()) {
            $content[] = ['type' => 'text/html', 'value' => $html];
        }

        return $content;
    }

    private function getAttachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $headers = $attachment->getPreparedHeaders();
            $filename = $headers->getHeaderParameter('Content-Disposition', 'filename');
            $disposition = $headers->getHeaderBody('Content-Disposition');

            $att = [
                'content' => base64_encode($attachment->getBody()),
                'type' => $headers->get('Content-Type')->getBody(),
                'filename' => $filename,
                'disposition' => $disposition,
            ];

            if ('inline' === $disposition) {
                $att['content_id'] = $attachment->hasContentId() ? $attachment->getContentId() : $filename;
            }

            $attachments[] = $att;
        }

        return $attachments;
    }

    private function getEndpoint(): ?string
    {
        $host = $this->host ?: str_replace('%region_dot%', '', self::HOST);
        if (null !== $this->region && 'global' !== $this->region && null === $this->host) {
            $host = str_replace('%region_dot%', $this->region.'.', self::HOST);
        }

        return $host.($this->port ? ':'.$this->port : '');
    }
}
