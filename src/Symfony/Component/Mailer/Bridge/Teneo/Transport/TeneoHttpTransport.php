<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractHttpTransport;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Posts the complete MIME message to the Teneo Submission API.
 *
 * @author Bram Van Daele <bram@teneo.be>
 */
final class TeneoHttpTransport extends AbstractHttpTransport
{
    use TeneoHeadersTrait;

    private const HOST = 'tlsrelay.teneo.be';

    private string $mailClass;

    /**
     * @param string|null $mailClass The name of the relay account; derived from a "mailclass-<name>@<host>" login when null
     */
    public function __construct(
        #[\SensitiveParameter] private string $username,
        #[\SensitiveParameter] private string $password,
        ?string $mailClass = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);

        $this->mailClass = $mailClass ?? self::mailClassOf($username) ?? throw new InvalidArgumentException('The Teneo mail class cannot be derived from the login, which must look like "mailclass-<name>@<host>".');
    }

    public function __toString(): string
    {
        return \sprintf('teneo+https://%s', $this->getEndpoint());
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return parent::send($this->withTeneoHeaders($message), $envelope);
    }

    protected function doSendHttp(SentMessage $message): ResponseInterface
    {
        $response = $this->client->request('POST', 'https://'.$this->getEndpoint().'/api/v1/send.json', [
            'json' => [
                'username' => $this->username,
                'password' => $this->password,
                'message' => [
                    'mailclass' => $this->mailClass,
                    'envelope_recipients' => array_map(static fn ($address) => $address->getEncodedAddress(), $message->getEnvelope()->getRecipients()),
                    'return_path' => $message->getEnvelope()->getSender()->getEncodedAddress(),
                    'mime' => $message->toString(),
                ],
            ],
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Teneo server.', $response, 0, $e);
        }

        // the API answers JSON with a "text/html" content type, so the body is decoded here instead of with toArray()
        $result = json_decode($content, true);

        if (!\is_array($result)) {
            throw new HttpTransportException('Unable to send an email: '.$content.\sprintf(' (code %d).', $statusCode), $response);
        }

        if (200 > $statusCode || 300 <= $statusCode || 1 !== ($result['success'] ?? null)) {
            throw new HttpTransportException(\sprintf('Unable to send an email: "%s" (reason "%s", code %d).', $result['error'] ?? 'unknown error', $result['result_reason'] ?? 'unknown', $statusCode), $response);
        }

        // the answer gives the Message-ID header with its angle brackets, the remote events give it without them
        $messageId = \is_string($result['message_id'] ?? null) ? trim($result['message_id'], '<>') : '';

        if ('' !== $messageId) {
            $message->setMessageId($messageId);
        }

        return $response;
    }

    /**
     * Returns the part between "mailclass-" and "@" of a relay login, or null when the login has another form.
     */
    private static function mailClassOf(#[\SensitiveParameter] string $login): ?string
    {
        return preg_match('/^mailclass-([^@]++)@/i', $login, $matches) ? $matches[1] : null;
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: self::HOST).($this->port ? ':'.$this->port : '');
    }
}
