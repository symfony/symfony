<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport;

use Symfony\Component\Mailer\DelayedEnvelope;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\LogicException;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class AbstractApiTransport extends AbstractHttpTransport
{
    abstract protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface;

    protected function doSendHttp(SentMessage $message): ResponseInterface
    {
        $originalMessage = $message->getOriginalMessage();
        if (!$originalMessage instanceof Message) {
            throw new RuntimeException(\sprintf('Unable to send message with the "%s" transport: the message must be an instance of "%s" (got "%s"). An API transport builds its payload from the message fields; use an SMTP transport to send a raw message.', static::class, Message::class, get_debug_type($originalMessage)));
        }

        try {
            $email = MessageConverter::toEmail($originalMessage);
        } catch (\Exception $e) {
            throw new RuntimeException(\sprintf('Unable to send message with the "%s" transport: ', static::class).$e->getMessage(), 0, $e);
        }

        $envelope = $this->preferFromOverReturnPath($email, $message->getEnvelope());

        return $this->doSendApi($message, $this->readBodies($this->addEnvelopeRecipientsToBcc($this->removeCopiesNotInEnvelope($email, $envelope), $envelope)), $envelope);
    }

    /**
     * @return Address[]
     */
    protected function getRecipients(Email $email, Envelope $envelope): array
    {
        $ccAndBcc = array_merge($email->getCc(), $email->getBcc());
        $getAddress = static fn (Address $address) => $address->getAddress();
        // Envelope::setRecipients() copies the addresses, so they are also compared by value, except "To" addresses
        $ccAndBccAddresses = array_diff(\array_map($getAddress, $ccAndBcc), \array_map($getAddress, $email->getTo()));

        return array_values(array_filter($envelope->getRecipients(), static fn (Address $address) => !\in_array($address, $ccAndBcc, true) && !\in_array($address->getAddress(), $ccAndBccAddresses, true)));
    }

    private function preferFromOverReturnPath(Email $email, Envelope $envelope): Envelope
    {
        $from = $email->getFrom()[0] ?? null;

        if (!$envelope instanceof DelayedEnvelope || !$from || $from->hasUnicodeLocalpart() || $email->getSender() || $envelope->getSender() !== $email->getReturnPath()) {
            return $envelope;
        }

        $envelope = clone $envelope;
        $envelope->setSender($from);

        return $envelope;
    }

    /**
     * An API sends the Cc and Bcc recipients of the email as they are, but a message goes only to the recipients of its envelope, for example when EnvelopeListener replaces them.
     */
    private function removeCopiesNotInEnvelope(Email $email, Envelope $envelope): Email
    {
        $recipients = array_flip(\array_map(static fn (Address $address) => $address->getAddress(), $envelope->getRecipients()));
        $isInEnvelope = static fn (Address $address) => isset($recipients[$address->getAddress()]);

        $cc = array_filter($email->getCc(), $isInEnvelope);
        $bcc = array_filter($email->getBcc(), $isInEnvelope);

        if (\count($cc) === \count($email->getCc()) && \count($bcc) === \count($email->getBcc())) {
            return $email;
        }

        $email = clone $email;
        $email->getHeaders()->remove('Cc');
        $email->getHeaders()->remove('Bcc');
        if ($cc) {
            $email->cc(...array_values($cc));
        }
        if ($bcc) {
            $email->bcc(...array_values($bcc));
        }

        return $email;
    }

    private function readBodies(Email $email): Email
    {
        $text = $email->getTextBody();
        $html = $email->getHtmlBody();

        if (!\is_resource($text) && !\is_resource($html)) {
            return $email;
        }

        $email = clone $email;
        if (\is_resource($text)) {
            $email->text($this->readBody($text), $email->getTextCharset());
        }
        if (\is_resource($html)) {
            $email->html($this->readBody($html), $email->getHtmlCharset());
        }

        return $email;
    }

    /**
     * @param resource $body
     */
    private function readBody($body): string
    {
        if (!stream_get_meta_data($body)['seekable'] && feof($body)) {
            throw new LogicException('The body of the email comes from a resource that cannot be read again.');
        }

        return (new TextPart($body))->getBody();
    }

    /**
     * An API shows all the "To" recipients to each other, so the recipients that are only in the envelope are sent as "Bcc" instead.
     */
    private function addEnvelopeRecipientsToBcc(Email $email, Envelope $envelope): Email
    {
        $getAddress = static function (Address $address) {
            return $address->getAddress();
        };
        $recipients = $envelope->getRecipients();
        $addresses = \array_map($getAddress, $recipients);
        $to = \array_map($getAddress, $email->getTo());

        // most APIs require a "To" recipient
        if (!array_intersect($to, $addresses) || !$hidden = array_diff($addresses, $to, \array_map($getAddress, array_merge($email->getCc(), $email->getBcc())))) {
            return $email;
        }

        return (clone $email)->addBcc(...array_values(array_intersect_key($recipients, $hidden)));
    }
}
