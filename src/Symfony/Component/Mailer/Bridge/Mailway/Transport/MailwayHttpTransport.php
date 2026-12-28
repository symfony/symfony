<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractHttpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Posts the complete MIME message to the HTTP API of Mailway.
 *
 * Tags, metadata and X-Mailway-* headers are sent as separate fields of the request.
 *
 * @see https://mailway.net/docs/api/send#send-a-raw-message
 */
final class MailwayHttpTransport extends AbstractHttpTransport
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private readonly ?string $region = null,
        private readonly bool $sandbox = false,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('mailway+https://%s', $this->getEndpoint());
    }

    protected function doSendHttp(SentMessage $message): ResponseInterface
    {
        $envelope = $message->getEnvelope();
        $mime = $message->toString();
        $meta = [
            'recipients' => array_map(static fn (Address $address) => $address->getEncodedAddress(), $envelope->getRecipients()),
            'sender' => $envelope->getSender()->getEncodedAddress(),
        ];
        $idempotencyKey = null;

        $original = $message->getOriginalMessage();
        if ($original instanceof Message) {
            [$options, $idempotencyKey, $names] = $this->readOptions($original->getHeaders());
            $meta += $options;
            $mime = $this->removeHeaders($mime, array_diff($names, $this->getSignedHeaders($original->getHeaders())));
        }

        try {
            $meta = json_encode($meta, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $e) {
            throw new TransportException('The Mailway options cannot be encoded as JSON: '.$e->getMessage(), 0, $e);
        }

        $form = new FormDataPart([
            'message' => new DataPart($mime, 'message.eml', 'message/rfc822'),
            'meta' => $meta,
        ]);

        $headers = $form->getPreparedHeaders()->toArray();
        if (null !== $idempotencyKey) {
            $headers[] = 'Idempotency-Key: '.$idempotencyKey;
        }

        $response = $this->client->request('POST', 'https://'.$this->getEndpoint().'/v1/send/mime', [
            'auth_bearer' => $this->apiKey,
            'headers' => $headers,
            'body' => $form->bodyToIterable(),
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (code %d).', $response->getStatusCode()), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Mailway server.', $response, 0, $e);
        }

        if (202 !== $statusCode || !\is_string($result['id'] ?? null)) {
            throw new HttpTransportException('Unable to send an email: '.$this->getErrorMessage($result, $response).\sprintf(' (code %d).', $statusCode), $response);
        }

        $message->setMessageId($result['id']);

        // Mailway stores rejected emails, and retrying through another transport could bypass a rule of the project
        if ('rejected' === ($result['status'] ?? null)) {
            $this->getLogger()->warning('Mailway received the email "{id}" but rejected it, so it is not sent.', ['id' => $result['id']]);
        }

        return $response;
    }

    /**
     * @return array{array<string, mixed>, ?string, list<string>} The fields of the API, the idempotency key and the lowercase names of the headers they come from
     */
    private function readOptions(Headers $headers): array
    {
        $options = $names = [];
        $idempotencyKey = null;

        foreach ($headers->all() as $name => $header) {
            if ('x-tag' !== $name && !str_starts_with($name, 'x-metadata-') && !str_starts_with($name, 'x-mailway-')) {
                continue;
            }

            if (str_starts_with($name, 'x-mailway-') && \in_array($name, $names, true)) {
                throw new InvalidArgumentException(\sprintf('The "%s" header must not be set more than once.', $header->getName()));
            }

            $names[] = $name;
            $value = $header instanceof UnstructuredHeader ? $header->getValue() : $header->getBodyAsString();

            match (true) {
                'x-tag' === $name => $options['tags'][] = $value,
                str_starts_with($name, 'x-metadata-') => $options['metadata'][substr($header->getName(), 11)] = $value,
                'x-mailway-category' === $name => $options['category'] = $value,
                'x-mailway-idempotency-key' === $name => $idempotencyKey = $value,
                'x-mailway-paused' === $name => $options['paused'] = $this->toBoolean($header, $value),
                'x-mailway-provider' === $name => $options['routing']['provider'] = array_map(trim(...), explode(',', $value)),
                'x-mailway-scheduled-at' === $name => $options['scheduled_at'] = $value,
                'x-mailway-strategy' === $name => $options['routing']['strategy'] = $value,
                default => throw new InvalidArgumentException(\sprintf('The "%s" header is not a Mailway option.', $header->getName())),
            };
        }

        if (isset($options['metadata'])) {
            $options['metadata'] = (object) $options['metadata'];
        }

        return [$options, $idempotencyKey, $names];
    }

    private function toBoolean(HeaderInterface $header, string $value): bool
    {
        if ('' === trim($value) || null === $boolean = filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)) {
            throw new InvalidArgumentException(\sprintf('The "%s" header must be "true" or "false", "%s" given.', $header->getName(), $value));
        }

        return $boolean;
    }

    /**
     * Returns the lowercase names of the headers that a DKIM signature covers: removing one of them would break the signature.
     *
     * @return list<string>
     */
    private function getSignedHeaders(Headers $headers): array
    {
        $names = [];
        foreach ($headers->all('DKIM-Signature') as $signature) {
            if (preg_match('/(?:^|;)\s*h\s*=([^;]*)/', $signature->getBodyAsString(), $matches)) {
                array_push($names, ...explode(':', strtolower(preg_replace('/\s+/', '', $matches[1]))));
            }
        }

        return $names;
    }

    /**
     * Removes headers from a serialized message and leaves every other byte as it is.
     *
     * @param string[] $names
     */
    private function removeHeaders(string $mime, array $names): string
    {
        if (!$names) {
            return $mime;
        }

        [$headers, $body] = explode("\r\n\r\n", $mime, 2);
        $pattern = \sprintf('/^(?:%s):[^\r\n]*+\r\n(?:[ \t][^\r\n]*+\r\n)*+/mi', implode('|', array_map(static fn (string $name) => preg_quote($name, '/'), $names)));

        return preg_replace($pattern, '', $headers."\r\n")."\r\n".$body;
    }

    private function getErrorMessage(array $result, ResponseInterface $response): string
    {
        $error = $result['error'] ?? null;
        if (!\is_string($error['message'] ?? null)) {
            return $response->getContent(false);
        }

        $message = $error['message'];
        if (\is_string($error['code'] ?? null)) {
            $message .= ' ['.$error['code'].']';
        }

        $details = [];
        foreach (\is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (\is_string($detail['field'] ?? null) && \is_string($detail['code'] ?? null)) {
                $details[] = $detail['field'].': '.$detail['code'];
            }
        }

        return $details ? $message.' ('.implode(', ', $details).')' : $message;
    }

    /**
     * A test key only works in the sandbox, which has its own host.
     */
    private function getEndpoint(): string
    {
        $sandbox = $this->sandbox || str_starts_with($this->apiKey, 'mw_test_');
        $host = $this->host ?: \sprintf('api.%smailway.%s', $this->region ? $this->region.'.' : '', $sandbox ? 'dev' : 'net');

        return $host.($this->port ? ':'.$this->port : '');
    }
}
