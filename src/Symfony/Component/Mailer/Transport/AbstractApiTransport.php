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

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class AbstractApiTransport extends AbstractHttpTransport
{
    abstract protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface;

    protected function doSendHttp(SentMessage $message): ResponseInterface
    {
        try {
            $email = MessageConverter::toEmail($message->getOriginalMessage());
        } catch (\Exception $e) {
            throw new RuntimeException(sprintf('Unable to send message with the "%s" transport: ', __CLASS__).$e->getMessage(), 0, $e);
        }

        return $this->doSendApi($message, $this->addEnvelopeRecipientsToBcc($email, $message->getEnvelope()), $message->getEnvelope());
    }

    protected function getRecipients(Email $email, Envelope $envelope): array
    {
        $ccAndBcc = array_merge($email->getCc(), $email->getBcc());
        $getAddress = static function (Address $address) {
            return $address->getAddress();
        };
        // Envelope::setRecipients() copies the addresses, so they are also compared by value, except "To" addresses
        $ccAndBccAddresses = array_diff(array_map($getAddress, $ccAndBcc), array_map($getAddress, $email->getTo()));

        return array_values(array_filter($envelope->getRecipients(), static function (Address $address) use ($ccAndBcc, $ccAndBccAddresses) {
            return false === \in_array($address, $ccAndBcc, true) && false === \in_array($address->getAddress(), $ccAndBccAddresses, true);
        }));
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
        $addresses = array_map($getAddress, $recipients);
        $to = array_map($getAddress, $email->getTo());

        // most APIs require a "To" recipient
        if (!array_intersect($to, $addresses) || !$hidden = array_diff($addresses, $to, array_map($getAddress, array_merge($email->getCc(), $email->getBcc())))) {
            return $email;
        }

        return (clone $email)->addBcc(...array_values(array_intersect_key($recipients, $hidden)));
    }
}
