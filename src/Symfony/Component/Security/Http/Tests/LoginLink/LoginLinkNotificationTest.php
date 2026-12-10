<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\LoginLink;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Security\Http\LoginLink\LoginLinkDetails;
use Symfony\Component\Security\Http\LoginLink\LoginLinkNotification;

class LoginLinkNotificationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ClockMock::register(LoginLinkNotification::class);
    }

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);
    }

    #[TestWith([30, '0 minutes'])]
    #[TestWith([60, '1 minute'])]
    #[TestWith([90, '1 minute'])]
    #[TestWith([600, '10 minutes'])]
    #[TestWith([3600, '1 hour'])]
    #[TestWith([7200, '2 hours'])]
    public function testSmsMessageTellsWhenTheLinkExpires(int $lifetime, string $expiresIn)
    {
        ClockMock::withClockMock(1577836800);
        $notification = new LoginLinkNotification(new LoginLinkDetails('https://example.com/login/verify', new \DateTimeImmutable('@'.(1577836800 + $lifetime))), 'Sign in');

        $message = $notification->asSmsMessage(new Recipient('', '+33612345678'));

        $this->assertSame(\sprintf('Click on the link to confirm you want to sign in. This link will expire in %s. https://example.com/login/verify', $expiresIn), $message->getSubject());
    }
}
