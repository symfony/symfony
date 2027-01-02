<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Galantis\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Galantis <support@galantis.com>
 */
final class GalantisApiTransport extends AbstractApiTransport
{
    private const HOST = 'api.engine.galantis.com';
    private const MAX_COPIES = 10;

    /**
     * The headers that have a field of their own in the API, or that Galantis writes on every email itself.
     */
    private const HEADERS_TO_BYPASS = ['from', 'sender', 'return-path', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'date', 'message-id', 'mime-version', 'content-type', 'content-transfer-encoding'];

    private const ALLOWED_HEADERS = ['in-reply-to', 'references', 'auto-submitted', 'importance'];

    /**
     * @param string|null $category What the emails are for: "transactional", "authentication" or "marketing"; the "X-Galantis-Category" header of an email wins over it
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly ?string $category = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('galantis+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        // a key per email, so that an HTTP client that retries the request does not send the email twice
        $idempotencyKey = $email->getHeaders()->get('X-Galantis-Idempotency-Key')?->getBodyAsString() ?? bin2hex(random_bytes(16));

        $response = $this->client->request('POST', 'https://'.$this->getEndpoint().'/api/v1/messages', [
            'auth_bearer' => $this->apiKey,
            'headers' => [
                'Accept' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
            ],
            'json' => $this->getPayload($email, $envelope),
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException(\sprintf('Unable to send an email: the answer cannot be read (code %d).', $response->getStatusCode()), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Galantis server.', $response, 0, $e);
        }

        if (202 !== $statusCode) {
            $this->throwError($result['error'] ?? [], $statusCode, $response);
        }

        match ($result['status'] ?? null) {
            'refused' => $this->throwRefusal($result),
            null => throw new HttpTransportException('Unable to send an email: the answer has no status.', $response),
            // Galantis keeps the email: it's "queued", or "waiting_for_approval" when somebody has to accept it first
            default => $sentMessage->setMessageId($result['id']),
        };

        return $response;
    }

    /**
     * A refusal is final and is about the recipient or the plan, not about the transport.
     *
     * It is no TransportExceptionInterface on purpose.
     * With one, a failover or round-robin transport would mark this transport as dead, and give the email of a person who does not want it to a provider that does not know about it.
     */
    private function throwRefusal(array $result): never
    {
        $decision = $result['decision'] ?? [];

        throw new RuntimeException($this->describe('Galantis refused the email, and nobody got it', $decision['reason'] ?? null, $result['refused_recipient'] ?? null, $decision['fix'] ?? null));
    }

    private function throwError(array $error, int $statusCode, ResponseInterface $response): never
    {
        $detail = $error['details'][0] ?? [];
        $rule = $detail['rule'] ?? $error['code'] ?? null;
        $message = $this->describe('Unable to send an email: '.($error['message'] ?? 'unknown error'), $rule, $detail['pointer'] ?? null, $error['fix'] ?? null, $statusCode);

        // another transport must not send this email: the address is refused, or somebody has to accept the email first
        if (\in_array($rule, ['recipient_not_accepted', 'approval_unavailable', 'approval_content_unsettled', 'approval_request_limit'], true)) {
            throw new RuntimeException($message);
        }

        // another request has the same key, so Galantis may have the email already
        if (str_starts_with($rule ?? '', 'idempotency_')) {
            throw new UnconfirmedDeliveryException($message);
        }

        throw new HttpTransportException($message, $response);
    }

    private function describe(string $message, ?string $reason, ?string $pointer, ?string $fix, ?int $statusCode = null): string
    {
        $context = array_filter([
            $reason ? \sprintf('reason "%s"', $reason) : null,
            $pointer ? \sprintf('at "%s"', $pointer) : null,
            $statusCode ? \sprintf('code %d', $statusCode) : null,
        ]);

        return rtrim($message, '.').($context ? ' ('.implode(', ', $context).')' : '').'.'.($fix ? ' '.$fix : '');
    }

    private function getPayload(Email $email, Envelope $envelope): array
    {
        [$attachments, $html] = $this->prepareAttachments($email);

        return array_filter([
            ...$this->prepareRecipients($email, $envelope),
            'from' => $this->getSingleAddress($email->getFrom() ?: [$envelope->getSender()], 'From'),
            'reply_to' => $this->getSingleAddress($email->getReplyTo(), 'Reply-To'),
            'subject' => $email->getSubject(),
            'text' => $this->toUtf8($email->getTextBody(), $email->getTextCharset()),
            'html' => $html,
            'attachments' => $attachments,
            'category' => $email->getHeaders()->get('X-Galantis-Category')?->getBodyAsString() ?? $this->category,
            ...$this->prepareHeadersAndTags($email),
        ], static fn ($value) => null !== $value && '' !== $value && [] !== $value);
    }

    /**
     * The API takes one address in "to" and up to 10 copies, all of them without a name.
     *
     * The other "To" addresses become copies that everybody sees, as in the original email.
     * An envelope recipient that neither "To" nor "Cc" names becomes a blind copy.
     *
     * @return array{to: string, cc: list<string>, bcc: list<string>}
     */
    private function prepareRecipients(Email $email, Envelope $envelope): array
    {
        if (!$email->getTo()) {
            throw new InvalidArgumentException('The Galantis API needs an address in "To": everybody who gets the email sees it, so a "Cc" or "Bcc" address is not used instead.');
        }

        $recipients = $this->indexAddresses($envelope->getRecipients());
        $visible = array_intersect_key($this->indexAddresses([...$email->getTo(), ...$email->getCc()]), $recipients);
        $blind = array_values(array_diff_key($recipients, $visible));
        $visible = array_values($visible);

        if (!$visible && 1 < \count($blind)) {
            throw new InvalidArgumentException(\sprintf('The envelope has %d recipients and the email names none of them in "To" or "Cc": the Galantis API would show the first one to the others.', \count($blind)));
        }

        $to = array_shift($visible) ?? array_shift($blind);

        if (self::MAX_COPIES < $copies = \count($visible) + \count($blind)) {
            throw new InvalidArgumentException(\sprintf('The Galantis API does not support more than %d recipients, %d given.', 1 + self::MAX_COPIES, 1 + $copies));
        }

        return ['to' => $to, 'cc' => $visible, 'bcc' => $blind];
    }

    /**
     * @param Address[] $addresses
     *
     * @return array<string, string>
     */
    private function indexAddresses(array $addresses): array
    {
        $indexed = [];
        foreach ($addresses as $address) {
            $indexed[mb_strtolower($address->getEncodedAddress(), 'UTF-8')] ??= $address->getEncodedAddress();
        }

        return $indexed;
    }

    /**
     * @param Address[] $addresses
     */
    private function getSingleAddress(array $addresses, string $header): ?string
    {
        if (1 < \count($addresses)) {
            throw new InvalidArgumentException(\sprintf('The Galantis API takes one "%s" address, %d given.', $header, \count($addresses)));
        }

        return $addresses ? reset($addresses)->toString() : null;
    }

    /**
     * @return array{headers: array<string, string>, tags: list<array{name: string, value: string}>}
     */
    private function prepareHeadersAndTags(Email $email): array
    {
        $headers = $tags = [];
        $tagCount = 0;

        foreach ($email->getHeaders()->all() as $name => $header) {
            if (\in_array($name, self::HEADERS_TO_BYPASS, true) || \in_array($name, ['x-galantis-category', 'x-galantis-idempotency-key'], true)) {
                continue;
            }

            if ($header instanceof TagHeader) {
                // every tag has a name in the API, and a name stands once
                $tags[] = ['name' => 1 === ++$tagCount ? 'tag' : 'tag-'.$tagCount, 'value' => $header->getValue()];
            } elseif ($header instanceof MetadataHeader) {
                $tags[] = ['name' => $header->getKey(), 'value' => $header->getValue()];
            } elseif ('x-track' === $name) {
                $this->checkTracking($email);
            } elseif (isset($headers[$name])) {
                throw new InvalidArgumentException(\sprintf('The Galantis API takes a header once, "%s" is given twice.', $header->getName()));
            } elseif (!str_starts_with($name, 'x-') && !\in_array($name, self::ALLOWED_HEADERS, true)) {
                throw new InvalidArgumentException(\sprintf('The Galantis API does not take the "%s" header: a custom header starts with "X-", or is "In-Reply-To", "References", "Auto-Submitted" or "Importance".', $header->getName()));
            } else {
                $headers[$name] = [$header->getName(), $this->getHeaderValue($header)];
            }
        }

        return ['headers' => array_column($headers, 1, 0), 'tags' => $tags];
    }

    private function getHeaderValue(HeaderInterface $header): string
    {
        // the API encodes the value itself
        return $header instanceof UnstructuredHeader && !$header instanceof ParameterizedHeader ? $header->getValue() : str_replace("\r\n", '', $header->getBodyAsString());
    }

    private function checkTracking(Email $email): void
    {
        $tracking = TrackingHeader::fromHeaders($email->getHeaders());

        if ($tracking?->getOpens() || $tracking?->getClicks()) {
            throw new InvalidArgumentException('Galantis tracks opens and clicks per sending domain, not per email.');
        }
    }

    /**
     * Gives an id to the files the HTML shows, and makes the HTML point to it.
     *
     * The id depends on the place and the content of the file alone.
     * Symfony generates another one each time an email is rendered, and the same "Idempotency-Key" is only accepted for the same request.
     *
     * @return array{list<array<string, string>>, string|null}
     */
    private function prepareAttachments(Email $email): array
    {
        $html = $this->toUtf8($email->getHtmlBody(), $email->getHtmlCharset());
        $attachments = $positions = [];

        foreach ($email->getAttachments() as $i => $part) {
            $filename = $part->getFilename() ?? '';
            $contentType = $this->getContentType($part);

            foreach ([$filename, $part->getName(), $part->hasContentId() ? $part->getContentId() : null] as $reference) {
                if (null !== $reference && '' !== $reference) {
                    $positions[$reference] ??= $i;
                }
            }

            $attachments[$i] = [
                // Twig names an image by its path
                'filename' => basename(str_replace('\\', '/', $filename)) ?: $this->generateFilename($i, $part),
                'content' => base64_encode($part->getBody()),
            ];

            if ('application/octet-stream' !== $contentType) {
                $attachments[$i]['content_type'] = $contentType;
            }
        }

        if (!$positions || null === $html) {
            return [$attachments, $html];
        }

        uksort($positions, static fn ($a, $b) => \strlen($b) <=> \strlen($a));
        $references = implode('|', \array_map(static fn ($reference) => preg_quote($reference, '/'), array_keys($positions)));

        $html = preg_replace_callback('/(?<![a-z0-9])cid:('.$references.')(?=["\'\s)>]|&(?:quot|apos|#0*3[49]);|$)/i', static function (array $matches) use (&$attachments, $positions): string {
            // the scheme is matched whatever its case, a reference is not
            if (null === $i = $positions[$matches[1]] ?? null) {
                return $matches[0];
            }

            $attachments[$i]['content_id'] = \sprintf('file-%d-%s', $i + 1, substr(hash('sha256', $attachments[$i]['content']), 0, 32));

            return 'cid:'.$attachments[$i]['content_id'];
        }, $html) ?? throw new InvalidArgumentException('The HTML of the email cannot be read.');

        return [$attachments, $html];
    }

    private function generateFilename(int $i, DataPart $part): string
    {
        $extension = MimeTypes::getDefault()->getExtensions($part->getContentType())[0] ?? null;

        return 'file-'.($i + 1).(null === $extension ? '' : '.'.$extension);
    }

    /**
     * Keeps the parameters of the type, such as the charset of a CSV file or the method of an invitation.
     */
    private function getContentType(DataPart $part): string
    {
        $contentType = $part->getContentType();
        $header = $part->getPreparedHeaders()->get('Content-Type');

        foreach ($header instanceof ParameterizedHeader ? $header->getParameters() : [] as $name => $value) {
            if ('name' !== $name) {
                $contentType .= \sprintf('; %s=%s', $name, $value);
            }
        }

        return $contentType;
    }

    private function toUtf8(?string $body, ?string $charset): ?string
    {
        if (null === $body || \in_array(strtolower($charset ?? 'utf-8'), ['utf-8', 'us-ascii'], true)) {
            return $body;
        }

        try {
            $converted = mb_convert_encoding($body, 'UTF-8', $charset);
        } catch (\ValueError) {
            $converted = false;
        }

        if (false === $converted) {
            throw new InvalidArgumentException(\sprintf('The Galantis API takes UTF-8, and the "%s" charset cannot be converted to it.', $charset));
        }

        return $converted;
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: self::HOST).($this->port ? ':'.$this->port : '');
    }
}
