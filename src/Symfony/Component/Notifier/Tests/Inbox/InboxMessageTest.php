<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Inbox;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Inbox\InboxMessage;
use Symfony\Component\Notifier\Notification\Notification;

class InboxMessageTest extends TestCase
{
    public function testFromNotification()
    {
        $notification = (new Notification('Hello'))->content('World')->importance(Notification::IMPORTANCE_URGENT);

        $this->assertEquals(new InboxMessage('Hello', 'World', Notification::IMPORTANCE_URGENT), InboxMessage::fromNotification($notification));
        $this->assertEquals(new InboxMessage('Hello', 'World', Notification::IMPORTANCE_URGENT, 'greeting', ['id' => 1]), InboxMessage::fromNotification($notification, ['id' => 1], 'greeting'));
    }
}
