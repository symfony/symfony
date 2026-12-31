<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailtrap\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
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

/**
 * @author Kevin Bond <kevinbond@gmail.com>
 */
final class MailtrapApiTransport extends AbstractApiTransport implements RemoteTemplateTransportInterface
{
    private const LIVE_API_HOST = 'send.api.mailtrap.io';
    private const SANDBOX_API_HOST = 'sandbox.api.mailtrap.io';
    private const HEADERS_TO_BYPASS = ['from', 'to', 'cc', 'bcc', 'subject', 'content-type', 'sender'];

    public function __construct(
        #[\SensitiveParameter] private string $token,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private ?int $inboxId = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        if (null !== $this->inboxId) {
            return \sprintf('mailtrap+sandbox://%s/?inboxId=%d', $this->getEndpoint(), $this->inboxId);
        }

        return \sprintf('mailtrap+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $response = $this->client->request('POST', 'https://'.$this->getEndpoint().'/api/send'.(null !== $this->inboxId ? '/'.$this->inboxId : ''), [
            'json' => $this->getPayload($email, $envelope),
            'auth_bearer' => $this->token,
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (code %d).', $statusCode), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Mailtrap server.', $response, 0, $e);
        }

        if (200 !== $statusCode) {
            $message = \is_array($result['errors'] ?? null) ? implode(', ', $result['errors']) : $response->getContent(false);

            throw new HttpTransportException(\sprintf('Unable to send email: "%s" (status code %d).', $message, $statusCode), $response);
        }

        return $response;
    }

    private function getPayload(Email $email, Envelope $envelope): array
    {
        $template = $email instanceof RemoteTemplateEmail ? $email->getRemoteTemplate() : null;

        $payload = [
            'from' => self::encodeEmail($envelope->getSender()),
            'to' => \array_map(self::encodeEmail(...), $this->getRecipients($email, $envelope)),
            'cc' => \array_map(self::encodeEmail(...), $email->getCc()),
            'bcc' => \array_map(self::encodeEmail(...), $email->getBcc()),
        ];
        if (null === $template) {
            $payload['subject'] = $email->getSubject();
            $payload['text'] = $email->getTextBody();
            $payload['html'] = $email->getHtmlBody();
        } else {
            if (null !== $email->getSubject()) {
                throw new InvalidArgumentException('Mailtrap does not support overriding the subject of a template; define the subject in the template itself.');
            }
            $payload['template_uuid'] = $template->getReference();
            if ($template->getVariables()) {
                $payload['template_variables'] = $template->getVariables();
            }
        }
        $payload['attachments'] = $this->getAttachments($email);

        foreach ($email->getHeaders()->all() as $name => $header) {
            if (\in_array($name, self::HEADERS_TO_BYPASS, true)) {
                continue;
            }

            if ($header instanceof TagHeader) {
                if (null !== $template) {
                    throw new InvalidArgumentException('Mailtrap does not allow a category when using a template; define the category in the template itself.');
                }
                if (isset($payload['category'])) {
                    throw new TransportException('Mailtrap only allows a single category per email.');
                }

                $payload['category'] = $header->getValue();

                continue;
            }

            if ($header instanceof MetadataHeader) {
                $payload['custom_variables'][$header->getKey()] = $header->getValue();

                continue;
            }

            $payload['headers'][$header->getName()] = $header->getBodyAsString();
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

    private static function encodeEmail(Address $address): array
    {
        return array_filter(['email' => $address->getEncodedAddress(), 'name' => $address->getName()], static fn (string $value) => '' !== $value);
    }

    private function getEndpoint(): string
    {
        if ($this->host) {
            $host = $this->host;
        } elseif (null !== $this->inboxId) {
            $host = self::SANDBOX_API_HOST;
        } else {
            $host = self::LIVE_API_HOST;
        }

        return $host.($this->port ? ':'.$this->port : '');
    }
}
