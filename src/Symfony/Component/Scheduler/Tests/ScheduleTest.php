<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

class ScheduleTest extends TestCase
{
    public function testCanAddCronMessagesWithDifferentTimezones()
    {
        $message = new \stdClass();
        $paris = RecurringMessage::cron('0 9 * * *', $message, 'Europe/Paris');
        $tokyo = RecurringMessage::cron('0 9 * * *', $message, 'Asia/Tokyo');
        $local = RecurringMessage::cron('0 9 * * *', $message);

        $schedule = (new Schedule())->add($paris, $tokyo, $local);

        $this->assertSame([$paris, $tokyo, $local], $schedule->getRecurringMessages());
    }

    public function testCanAddPeriodicMessagesWithDifferentTimeBounds()
    {
        $message = new \stdClass();
        $morning = RecurringMessage::every(86400, $message, '09:00 UTC');
        $afternoon = RecurringMessage::every(86400, $message, '15:00 UTC');
        $untilFriday = RecurringMessage::every(86400, $message, '09:00 UTC', 'next Friday');

        $schedule = (new Schedule())->add($morning, $afternoon, $untilFriday);

        $this->assertSame([$morning, $afternoon, $untilFriday], $schedule->getRecurringMessages());
        $this->assertNotSame($morning->withJitter()->getId(), $afternoon->withJitter()->getId());
    }

    public function testCannotAddDuplicateMessage()
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::cron('* * * * *', new \stdClass()));

        $this->expectException(LogicException::class);

        $schedule->add(RecurringMessage::cron('* * * * *', new \stdClass()));
    }
}
