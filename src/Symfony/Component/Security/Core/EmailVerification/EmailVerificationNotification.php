<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\EmailVerification;

use Symfony\Component\Security\Core\Link\AbstractLinkNotification;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends the link that verifies an email address, using the Notifier component.
 *
 * It is only sent by email, because receiving the link any other way would not prove anything about the address.
 *
 * The default text is in English. Pass a translator to translate it with the "security" domain, or call content() to replace it.
 */
class EmailVerificationNotification extends AbstractLinkNotification
{
    public function __construct(#[\SensitiveParameter] string $url, \DateTimeImmutable $expiresAt, string $subject, ?TranslatorInterface $translator = null)
    {
        parent::__construct($url, $expiresAt, $subject, ['email'], $translator, 'Click on the link below to verify your email address.', 'Verify your email address');
    }
}
