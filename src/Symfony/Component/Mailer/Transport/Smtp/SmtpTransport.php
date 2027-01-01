<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport\Smtp;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\LogicException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\StoppableTransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends emails over SMTP.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Chris Corbyn
 */
class SmtpTransport extends AbstractTransport implements StoppableTransportInterface
{
    private bool $started = false;
    private int $restartThreshold = 100;
    private int $restartThresholdSleep = 0;
    private int $restartCounter = 0;
    private int $pingThreshold = 100;
    private float $lastMessageTime = 0;
    private AbstractStream $stream;
    private string $domain = '[127.0.0.1]';

    public function __construct(?AbstractStream $stream = null, ?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null)
    {
        parent::__construct($dispatcher, $logger);

        $this->stream = $stream ?? new SocketStream();
    }

    public function getStream(): AbstractStream
    {
        return $this->stream;
    }

    /**
     * Sets the maximum number of messages to send before re-starting the transport.
     *
     * By default, the threshold is set to 100 (and no sleep at restart).
     *
     * @param int $threshold The maximum number of messages (0 to disable)
     * @param int $sleep     The number of seconds to sleep between stopping and re-starting the transport
     *
     * @return $this
     */
    public function setRestartThreshold(int $threshold, int $sleep = 0): static
    {
        $this->restartThreshold = $threshold;
        $this->restartThresholdSleep = $sleep;

        return $this;
    }

    /**
     * Sets the minimum number of seconds required between two messages, before the server is pinged.
     * If the transport wants to send a message and the time since the last message exceeds the specified threshold,
     * the transport will ping the server first (NOOP command) to check if the connection is still alive.
     * Otherwise the message will be sent without pinging the server first.
     *
     * Do not set the threshold too low, as the SMTP server may drop the connection if there are too many
     * non-mail commands (like pinging the server with NOOP).
     *
     * By default, the threshold is set to 100 seconds.
     *
     * @param int $seconds The minimum number of seconds between two messages required to ping the server
     *
     * @return $this
     */
    public function setPingThreshold(int $seconds): static
    {
        $this->pingThreshold = $seconds;

        return $this;
    }

    /**
     * Sets the name of the local domain that will be used in HELO.
     *
     * This should be a fully-qualified domain name and should be truly the domain
     * you're using.
     *
     * If your server does not have a domain name, use the IP address. This will
     * automatically be wrapped in square brackets as described in RFC 5321,
     * section 4.1.3.
     *
     * @return $this
     */
    public function setLocalDomain(string $domain): static
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $domain)) {
            throw new InvalidArgumentException('The local domain name must not contain control characters.');
        }

        if ('' !== $domain && '[' !== $domain[0]) {
            if (filter_var($domain, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
                $domain = '['.$domain.']';
            } elseif (filter_var($domain, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                $domain = '[IPv6:'.$domain.']';
            }
        }

        $this->domain = $domain;

        return $this;
    }

    /**
     * Gets the name of the domain that will be used in HELO.
     *
     * If an IP address was specified, this will be returned wrapped in square
     * brackets as described in RFC 5321, section 4.1.3.
     */
    public function getLocalDomain(): string
    {
        return $this->domain;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $message = parent::send($message, $envelope);
        } catch (TransportExceptionInterface $e) {
            if ($this->started) {
                if ($e instanceof UnexpectedResponseException && 421 !== $e->getCode()) {
                    // The server replied with an unexpected code: the connection is
                    // still in sync, so it can be reused after resetting the session.
                    try {
                        $this->executeCommand("RSET\r\n", [250]);
                    } catch (TransportExceptionInterface) {
                        // The next message must start a new transaction on a clean connection.
                        $this->stop();
                    }
                } else {
                    // A 421 means the server is closing the channel, and any other
                    // failure (timeout, broken pipe, ...) may have left an
                    // unread reply in the socket buffer. Reusing the connection would
                    // desync every following command, so close it and reconnect on the
                    // next message.
                    $this->stop();
                }
            }

            throw $e;
        }

        $this->checkRestartThreshold();

        return $message;
    }

    protected function parseMessageId(string $mtaResult): string
    {
        // an id without a prefix must contain a digit, so that a word like "queued" is not taken as the id
        return preg_match('/^250 (?:\S+ )?Ok:?+ (?:queued as |ids?=|(?=[A-Z._-]*+\d))(?P<id>[A-Z0-9._-]++)/im', $mtaResult, $matches) ? $matches['id'] : '';
    }

    public function __toString(): string
    {
        if ($this->stream instanceof SocketStream) {
            if (null !== $unixSocket = $this->stream->getUnixSocket()) {
                return 'smtp://'.$this->stream->getHost().'?unix_socket='.str_replace('%2F', '/', rawurlencode($unixSocket));
            }

            $name = \sprintf('smtp%s://%s', ($tls = $this->stream->isTLS()) ? 's' : '', $this->stream->getHost());
            $port = $this->stream->getPort();
            if (!(25 === $port || ($tls && 465 === $port))) {
                $name .= ':'.$port;
            }

            return $name;
        }

        return 'smtp://sendmail';
    }

    /**
     * Runs a command against the stream, expecting the given response codes.
     *
     * @param int[] $codes
     *
     * @throws TransportException when an invalid response if received
     */
    public function executeCommand(string $command, array $codes): string
    {
        $this->stream->write($command);

        try {
            $response = $this->getFullResponse();
            $this->assertResponseCode($response, $codes);
        } catch (TransportException $e) {
            // without a complete status code in the reply to the end of the data, the server may or may not have accepted the message
            if ("\r\n.\r\n" !== $command || ($e instanceof UnexpectedResponseException && 100 <= $e->getCode())) {
                throw $e;
            }

            throw new UnconfirmedDeliveryException(\sprintf('The server did not confirm that it accepted the message: "%s"', $e->getMessage()), 0, $e);
        }

        return $response;
    }

    protected function doSend(SentMessage $message): void
    {
        if (microtime(true) - $this->lastMessageTime > $this->pingThreshold) {
            $this->ping();
        }

        try {
            if (!$this->started) {
                $this->start();
            }

            $envelope = $message->getEnvelope();
            $recipients = \array_map(static fn (Address $recipient) => $recipient->getEncodedAddress(), $envelope->getRecipients());
            $this->doMailFromCommand($envelope->getSender()->getEncodedAddress(), $envelope->anyAddressHasUnicodeLocalpart());
            foreach ($recipients as $recipient) {
                $this->doRcptToCommand($recipient);
            }

            $this->executeCommand("DATA\r\n", [354]);
            try {
                foreach (self::encodeData($message->toIterable()) as $chunk) {
                    $this->stream->write($chunk, false);
                }
                $this->stream->flush();
            } catch (\Throwable $e) {
                $this->stream->terminate();
                $this->started = false;
                $this->getLogger()->debug(\sprintf('Email transport "%s" stopped', __CLASS__));
                throw $e;
            }
            $mtaResult = $this->executeCommand("\r\n.\r\n", [250]);
            $message->appendDebug($this->stream->getDebug());
            $this->lastMessageTime = microtime(true);

            if ($mtaResult && $messageId = $this->parseMessageId($mtaResult)) {
                $message->setMessageId($messageId);
            }
        } catch (TransportExceptionInterface $e) {
            $e->appendDebug($this->stream->getDebug());
            $this->lastMessageTime = 0;
            throw $e;
        }
    }

    protected function serverSupportsSmtpUtf8(): bool
    {
        return false;
    }

    private function doHeloCommand(): void
    {
        $this->executeCommand(\sprintf("HELO %s\r\n", $this->domain), [250]);
    }

    private function doMailFromCommand(string $address, bool $smtputf8): void
    {
        if ($smtputf8 && !$this->serverSupportsSmtpUtf8()) {
            throw new InvalidArgumentException('The SMTP server does not support the SMTPUTF8 extension required to send to addresses with non-ASCII characters in their local-part.');
        }
        $this->executeCommand(\sprintf("MAIL FROM:<%s>%s\r\n", $address, $smtputf8 ? ' SMTPUTF8' : ''), [250]);
    }

    private function doRcptToCommand(string $address): void
    {
        $this->executeCommand(\sprintf("RCPT TO:<%s>\r\n", $address), [250, 251, 252]);
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->getLogger()->debug(\sprintf('Email transport "%s" starting', __CLASS__));

        $this->stream->initialize();

        try {
            $this->assertResponseCode($this->getFullResponse(), [220]);
            $this->doHeloCommand();
        } catch (TransportExceptionInterface $e) {
            $this->stream->terminate();

            throw $e;
        }

        $this->started = true;
        $this->lastMessageTime = 0;

        $this->getLogger()->debug(\sprintf('Email transport "%s" started', __CLASS__));
    }

    /**
     * Manually disconnect from the SMTP server.
     *
     * In most cases this is not necessary since the disconnect happens automatically on termination.
     * In cases of long-running scripts, this might however make sense to avoid keeping an open
     * connection to the SMTP server in between sending emails.
     */
    public function stop(): void
    {
        if (!$this->started) {
            return;
        }

        $this->getLogger()->debug(\sprintf('Email transport "%s" stopping', __CLASS__));

        try {
            $this->executeCommand("QUIT\r\n", [221]);
        } catch (TransportExceptionInterface) {
        } finally {
            $this->stream->terminate();
            $this->started = false;
            $this->getLogger()->debug(\sprintf('Email transport "%s" stopped', __CLASS__));
        }
    }

    private function ping(): void
    {
        if (!$this->started) {
            return;
        }

        try {
            $this->executeCommand("NOOP\r\n", [250]);

            if ($this->stream->hasPendingData()) {
                // The server queued another reply, typically a 421 closing the channel.
                // The next command would read it as its own reply, so reconnect instead.
                $this->stop();
            }
        } catch (TransportExceptionInterface) {
            $this->stop();
        }
    }

    /**
     * @throws TransportException if a response code is incorrect
     */
    private function assertResponseCode(string $response, array $codes): void
    {
        if (!$codes) {
            throw new LogicException('You must set the expected response code.');
        }

        [$code] = sscanf($response, '%3d');
        $valid = \in_array($code, $codes);

        if (!$valid || !$response) {
            $codeStr = $code ? \sprintf('code "%s"', $code) : 'empty code';
            $responseStr = $response ? \sprintf(', with message "%s"', trim($response)) : '';

            throw new UnexpectedResponseException(\sprintf('Expected response code "%s" but got ', implode('/', $codes)).$codeStr.$responseStr.'.', $code ?: 0);
        }
    }

    private function getFullResponse(): string
    {
        $response = '';
        do {
            $line = $this->stream->readLine();
            if ('' === $line && '' !== $response) {
                throw new TransportException('Incomplete multiline SMTP response.');
            }
            $response .= $line;
        } while ($line && isset($line[3]) && '' !== trim($line[3]));

        return $response;
    }

    private static function encodeData(iterable $chunks): \Generator
    {
        $atLineStart = true;
        $carry = '';

        foreach ($chunks as $chunk) {
            $chunk = $carry.$chunk;
            $carry = '';

            if ("\r" === substr($chunk, -1)) {
                $carry = "\r";
                $chunk = substr($chunk, 0, -1);
            }

            if ('' === $chunk) {
                continue;
            }

            $chunk = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $chunk));
            $chunk = str_replace("\r\n.", "\r\n..", $chunk);

            if ($atLineStart && '.' === $chunk[0]) {
                $chunk = '.'.$chunk;
            }

            $atLineStart = "\n" === substr($chunk, -1);

            yield $chunk;
        }

        if ('' !== $carry) {
            yield "\r\n";
        }
    }

    private function checkRestartThreshold(): void
    {
        // when using sendmail via non-interactive mode, the transport is never "started"
        if (!$this->started) {
            return;
        }

        ++$this->restartCounter;
        if (0 >= $this->restartThreshold || $this->restartCounter < $this->restartThreshold) {
            return;
        }

        $this->stop();
        if (0 < $sleep = $this->restartThresholdSleep) {
            $this->getLogger()->debug(\sprintf('Email transport "%s" sleeps for %d seconds after stopping', __CLASS__, $sleep));

            sleep($sleep);
        }
        $this->restartCounter = 0;
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    public function __destruct()
    {
        $this->stop();
    }
}
