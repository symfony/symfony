<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\ResetPassword;

use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\SmsNotificationInterface;
use Symfony\Component\Notifier\Recipient\SmsRecipientInterface;
use Symfony\Component\Security\Core\Link\AbstractLinkNotification;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends the link to choose a new password by email or SMS, using the Notifier component.
 *
 * The default text is in English. Pass a translator to translate it with the "security" domain, or call content() to replace it.
 */
class ResetPasswordNotification extends AbstractLinkNotification implements SmsNotificationInterface
{
    public function __construct(
        #[\SensitiveParameter] private string $url,
        \DateTimeImmutable $expiresAt,
        string $subject,
        array $channels = [],
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($url, $expiresAt, $subject, $channels, $translator, 'Click on the link below to choose a new password.', 'Reset your password');
    }

    public function asSmsMessage(SmsRecipientInterface $recipient, ?string $transport = null): ?SmsMessage
    {
        return new SmsMessage($recipient->getPhone(), $this->getText().' '.$this->url);
    }
}
