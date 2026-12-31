<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\ResetPassword;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordNotification;

class ResetPasswordNotificationTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testTheEmailHasAButtonWithTheLink()
    {
        $email = $this->createNotification()->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertSame('jane@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('Reset your password', $email->getSubject());
        $this->assertSame('Click on the link below to choose a new password. This link will expire in 1 hour. If you did not ask for it, you can ignore this message.', $email->getContext()['content']);
        $this->assertSame('Reset your password', $email->getContext()['action_text']);
        $this->assertSame('https://example.com/reset-password/s3cret', $email->getContext()['action_url']);
        $this->assertNull($email->getContext()['importance']);
    }

    public function testTheSmsEndsWithTheLink()
    {
        $message = $this->createNotification()->asSmsMessage(new Recipient('', '+33612345678'));

        $this->assertSame('+33612345678', $message->getPhone());
        $this->assertSame('Click on the link below to choose a new password. This link will expire in 1 hour. If you did not ask for it, you can ignore this message. https://example.com/reset-password/s3cret', $message->getSubject());
    }

    public function testTheTextOfTheSmsCanBeReplaced()
    {
        $message = $this->createNotification()->content('This link works for an hour.')->asSmsMessage(new Recipient('', '+33612345678'));

        $this->assertSame('This link works for an hour. https://example.com/reset-password/s3cret', $message->getSubject());
    }

    private function createNotification(): ResetPasswordNotification
    {
        return new ResetPasswordNotification('https://example.com/reset-password/s3cret', self::mockTime('2027-01-01 12:00:00 UTC')->now()->modify('+1 hour'), 'Reset your password');
    }
}
