<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Pushover\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Pushover\PushoverOptions;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Notification\Notification;

final class PushoverOptionsTest extends TestCase
{
    public function testSound()
    {
        $this->assertSame(['sound' => 'updown'], (new PushoverOptions())->sound('updown')->toArray());
    }

    #[TestWith([Notification::IMPORTANCE_URGENT, ['priority' => 2, 'retry' => 60, 'expire' => 1800]])]
    #[TestWith([Notification::IMPORTANCE_HIGH, ['priority' => 1]])]
    #[TestWith([Notification::IMPORTANCE_LOW, ['priority' => -1]])]
    public function testFromNotification(string $importance, array $expectedOptions)
    {
        $notification = (new Notification('Backup failed'))->importance($importance);

        $this->assertSame(['title' => 'Backup failed'] + $expectedOptions, PushoverOptions::fromNotification($notification)->toArray());
    }

    public function testInvalidSound()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pushover notification sound must be one of');

        (new PushoverOptions())->sound('invalid');
    }
}
