<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mime\Crypto\SMimeEncrypter;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Message;

/**
 * Encrypts messages using S/MIME.
 *
 * @author Elías Fernández
 */
final class SmimeEncryptedMessageListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly SmimeCertificateRepositoryInterface $smimeRepository,
        private readonly ?int $cipher = null,
    ) {
    }

    public function onMessage(MessageEvent $event): void
    {
        $message = $event->getMessage();
        if (!$message instanceof Message) {
            return;
        }
        if (!$message->getHeaders()->has('X-SMime-Encrypt')) {
            return;
        }
        $message->getHeaders()->remove('X-SMime-Encrypt');
        $certificatePaths = [];
        foreach ($event->getEnvelope()->getRecipients() as $recipient) {
            $certificatePath = $this->smimeRepository->findCertificatePathFor($recipient->getAddress());
            if (null === $certificatePath) {
                return;
            }
            $certificatePaths[] = $certificatePath;
        }
        if (!$certificatePaths) {
            return;
        }

        if ($bccRecipients = $this->getDisclosedBccRecipients($message->getHeaders(), $event->getEnvelope())) {
            throw new RuntimeException(\sprintf('Unable to encrypt the message for the Bcc recipient(s) "%s" and for other recipients at once: an S/MIME message identifies the certificate of each of its recipients. Send the blind copies as separate messages.', implode('", "', $bccRecipients)));
        }

        $encrypter = new SMimeEncrypter($certificatePaths, $this->cipher);

        $event->setMessage($encrypter->encrypt($message));
    }

    /**
     * @return string[]
     */
    private function getDisclosedBccRecipients(Headers $headers, Envelope $envelope): array
    {
        $sender = strtolower($envelope->getSender()->getAddress());
        $recipients = [];
        foreach ($envelope->getRecipients() as $recipient) {
            if ($sender !== $address = strtolower($recipient->getAddress())) {
                $recipients[$address] = $recipient->getAddress();
            }
        }

        if (\count($recipients) < 2) {
            return [];
        }

        return array_values(array_diff_key(
            $recipients,
            $this->getAddresses($headers, 'To'),
            $this->getAddresses($headers, 'Cc'),
        ));
    }

    /**
     * @return array<string, true>
     */
    private function getAddresses(Headers $headers, string $name): array
    {
        $addresses = [];
        foreach ($headers->all($name) as $header) {
            if (!$header instanceof MailboxListHeader) {
                continue;
            }
            foreach ($header->getAddresses() as $address) {
                $addresses[strtolower($address->getAddress())] = true;
            }
        }

        return $addresses;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => ['onMessage', -128],
        ];
    }
}
