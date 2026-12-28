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
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * @see https://mailway.net/docs/smtp
 */
final class MailwaySmtpTransport extends EsmtpTransport
{
    /**
     * Ports 465 (the default) and 2465 use implicit TLS. Any other port uses STARTTLS.
     */
    public function __construct(string $username, #[\SensitiveParameter] string $password, ?string $host = null, ?int $port = null, ?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null, ?string $region = null, bool $sandbox = false)
    {
        $host ??= \sprintf('smtp.%smailway.%s', $region ? $region.'.' : '', $sandbox ? 'dev' : 'net');
        $port ??= 465;

        parent::__construct($host, $port, \in_array($port, [465, 2465], true), $dispatcher, $logger);

        $this->setRequireTls(true);
        $this->setUsername($username);
        $this->setPassword($password);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Message) {
            $message = clone $message;
            $this->addMailwayHeaders($message->getHeaders());
        }

        return parent::send($message, $envelope);
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if ($original instanceof Message) {
            foreach ($original->getHeaders()->all() as $name => $header) {
                // The relay ignores the other options, so a paused email, for example, would be sent immediately
                if (str_starts_with($name, 'x-mailway-') && !\in_array($name, ['x-mailway-category', 'x-mailway-scheduled-at', 'x-mailway-tag'], true) && !str_starts_with($name, 'x-mailway-metadata-')) {
                    throw new InvalidArgumentException(\sprintf('The SMTP relay of Mailway does not support the "%s" header, use the "mailway+https" scheme instead.', $header->getName()));
                }
            }
        }

        parent::doSend($message);
    }

    protected function parseMessageId(string $mtaResult): string
    {
        return preg_match('/^250 2\.0\.0 Received as (m\.[0-9a-z]{26})\b/m', $mtaResult, $matches) ? $matches[1] : '';
    }

    /**
     * Converts the tag and metadata headers to the ones that the relay reads.
     */
    private function addMailwayHeaders(Headers $headers): void
    {
        // Removing a header that a DKIM signature covers would break the signature
        $signed = $headers->has('DKIM-Signature');

        foreach ($headers->all() as $name => $header) {
            if ('x-tag' === $name) {
                $mailwayName = 'X-Mailway-Tag';
            } elseif (str_starts_with($name, 'x-metadata-')) {
                $mailwayName = 'X-Mailway-Metadata-'.substr($header->getName(), 11);
            } else {
                continue;
            }

            $headers->addTextHeader($mailwayName, $header instanceof UnstructuredHeader ? $header->getValue() : $header->getBodyAsString());

            if (!$signed) {
                $headers->remove($name);
            }
        }
    }
}
