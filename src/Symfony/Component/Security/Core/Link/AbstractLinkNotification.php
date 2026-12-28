<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Link;

use Symfony\Bridge\Twig\Mime\NotificationEmail;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Holds what the notifications that send a link with an expiry time have in common: the email and the default text.
 *
 * @internal
 */
abstract class AbstractLinkNotification extends Notification implements EmailNotificationInterface
{
    /**
     * @param string $introduction The first sentence of the default text, that tells what the link is for
     * @param string $action       The label of the button
     */
    public function __construct(
        #[\SensitiveParameter] private string $url,
        private \DateTimeImmutable $expiresAt,
        string $subject,
        array $channels,
        private ?TranslatorInterface $translator,
        private string $introduction,
        private string $action,
    ) {
        parent::__construct($subject, $channels);
    }

    public function asEmailMessage(EmailRecipientInterface $recipient, ?string $transport = null): ?EmailMessage
    {
        if (!class_exists(NotificationEmail::class)) {
            throw new \LogicException(\sprintf('The "%s()" method requires symfony/twig-bridge. Try running "composer require symfony/twig-bridge".', __METHOD__));
        }

        $email = NotificationEmail::asPublicEmail()
            ->to($recipient->getEmail())
            ->subject($this->getSubject())
            ->content($this->getText())
            ->action($this->trans($this->action), $this->url)
        ;

        return new EmailMessage($email);
    }

    protected function getText(): string
    {
        return $this->getContent() ?: implode(' ', [
            $this->trans($this->introduction),
            $this->getExpiration(),
            $this->trans('If you did not ask for it, you can ignore this message.'),
        ]);
    }

    private function getExpiration(): string
    {
        $now = class_exists(Clock::class) ? Clock::get()->now()->getTimestamp() : time();
        // rounding first, because some seconds can pass between the creation of the token and this message
        $minutes = (int) round(($this->expiresAt->getTimestamp() - $now) / 60);

        [$count, $expiration] = match (true) {
            1 === $minutes => [1, 'This link will expire in %count% minute.'],
            $minutes < 60 => [$minutes, 'This link will expire in %count% minutes.'],
            $minutes < 120 => [1, 'This link will expire in %count% hour.'],
            default => [intdiv($minutes, 60), 'This link will expire in %count% hours.'],
        };

        return $this->trans($expiration, ['%count%' => $count]);
    }

    private function trans(string $message, array $parameters = []): string
    {
        return $this->translator?->trans($message, $parameters, 'security') ?? strtr($message, $parameters);
    }
}
