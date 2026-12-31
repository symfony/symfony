<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\EmailVerification;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Security\Core\EmailVerification\EmailVerificationNotification;

class EmailVerificationNotificationTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testTheEmailHasAButtonWithTheLink()
    {
        $email = $this->createNotification()->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertSame('jane@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('Welcome', $email->getSubject());
        $this->assertSame('Click on the link below to verify your email address. This link will expire in 1 hour. If you did not ask for it, you can ignore this message.', $email->getContext()['content']);
        $this->assertSame('Verify your email address', $email->getContext()['action_text']);
        $this->assertSame('https://example.com/verify-email/7/t0ken', $email->getContext()['action_url']);
        $this->assertNull($email->getContext()['importance']);
    }

    public function testTheLinkIsOnlySentByEmail()
    {
        $this->assertSame(['email'], $this->createNotification()->getChannels(new Recipient('jane@example.com', '+33612345678')));
    }

    private function createNotification(): EmailVerificationNotification
    {
        return new EmailVerificationNotification('https://example.com/verify-email/7/t0ken', self::mockTime('2027-01-01 12:00:00 UTC')->now()->modify('+1 hour'), 'Welcome');
    }
}
