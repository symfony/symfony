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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Contracts\Cache\CacheInterface;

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

    public function testCloneKeepsTheLockAndTheStateAndDetachesTheMessages()
    {
        $schedule = (new Schedule())
            ->lock($lock = $this->createStub(LockInterface::class))
            ->stateful($state = $this->createStub(CacheInterface::class));
        $schedule->add(RecurringMessage::cron('* * * * *', new \stdClass()));

        $new = clone $schedule;
        $new->add(RecurringMessage::cron('*/5 * * * *', new \stdClass()));

        $this->assertSame($lock, $new->getLock());
        $this->assertSame($state, $new->getState());
        $this->assertCount(1, $schedule->getRecurringMessages());
        $this->assertCount(2, $new->getRecurringMessages());
    }

    public function testTheListenersAreKeptOnTheScheduleItself()
    {
        $schedule = (new Schedule())
            ->before(static fn () => null)
            ->after(static fn () => null)
            ->onFailure(static fn () => null);

        $this->assertSame(
            [PreRunEvent::class, PostRunEvent::class, FailureEvent::class],
            array_keys($schedule->getEventDispatcher()->getListeners())
        );
    }

    public function testCloneDetachesTheListeners()
    {
        $schedule = (new Schedule())->before(static fn () => null);

        $new = clone $schedule;
        $new->after(static fn () => null);

        $this->assertSame([PreRunEvent::class], array_keys($schedule->getEventDispatcher()->getListeners()));
        $this->assertSame([PreRunEvent::class, PostRunEvent::class], array_keys($new->getEventDispatcher()->getListeners()));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testPassingAnEventDispatcherIsDeprecated()
    {
        $this->expectUserDeprecationMessage('Since symfony/scheduler 8.2: Passing an event dispatcher to "Symfony\\Component\\Scheduler\\Schedule::__construct()" is deprecated, the argument will be removed in 9.0.');

        new Schedule(new EventDispatcher());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testWithIsDeprecated()
    {
        $this->expectUserDeprecationMessage('Since symfony/scheduler 8.2: The "Symfony\Component\Scheduler\Schedule::with()" method is deprecated and will be removed in 9.0, clone the schedule or use "add()" on a new "Symfony\Component\Scheduler\Schedule" instead.');

        (new Schedule())->with(RecurringMessage::cron('* * * * *', new \stdClass()));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testWithDoesNotCarryTheLockAndTheState()
    {
        $schedule = (new Schedule())
            ->lock($this->createStub(LockInterface::class))
            ->stateful($this->createStub(CacheInterface::class));

        $new = $schedule->with(RecurringMessage::cron('* * * * *', new \stdClass()));

        $this->assertNull($new->getLock());
        $this->assertNull($new->getState());
    }

    public function testMaxRunDelay()
    {
        $schedule = new Schedule();

        $this->assertNull($schedule->getMaxRunDelay());
        $this->assertSame(30, $schedule->maxRunDelay('30 minutes')->getMaxRunDelay()->i);
        $this->assertSame(90, $schedule->maxRunDelay(90)->getMaxRunDelay()->s);
        $this->assertSame(1800, $schedule->maxRunDelay('1800')->getMaxRunDelay()->s);
        $this->assertSame(30, $schedule->maxRunDelay('PT30M')->getMaxRunDelay()->i);
        $this->assertSame($interval = new \DateInterval('PT1H'), $schedule->maxRunDelay($interval)->getMaxRunDelay());
        $this->assertNull($schedule->maxRunDelay(null)->getMaxRunDelay());
    }

    public function testMaxRunDelayRejectsAnInvalidString()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid maximum run delay "not a delay": a number of seconds, an ISO 8601 duration or a relative date string like "30 minutes" is expected.');

        (new Schedule())->maxRunDelay('not a delay');
    }

    #[TestWith([-1])]
    #[TestWith([0])]
    #[TestWith(['0'])]
    public function testMaxRunDelayRejectsANonPositiveNumberOfSeconds(int|string $delay)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The maximum run delay must be a positive number of seconds, %d given.', $delay));

        (new Schedule())->maxRunDelay($delay);
    }

    #[DataProvider('provideNonPositiveDurations')]
    public function testMaxRunDelayRejectsANonPositiveDuration(\DateInterval|string $delay)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum run delay must be a positive duration.');

        (new Schedule())->maxRunDelay($delay);
    }

    #[TestWith(['1 month -30 days'])]
    #[TestWith(['1 hour -10 minutes'])]
    public function testMaxRunDelayRejectsADurationThatMixesPositiveAndNegativeParts(string $delay)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum run delay cannot mix positive and negative parts.');

        (new Schedule())->maxRunDelay($delay);
    }

    public static function provideNonPositiveDurations(): iterable
    {
        yield ['0 seconds'];
        yield ['now'];
        yield ['-30 minutes'];
        yield ['1 hour ago'];
        yield ['PT0S'];
        yield [new \DateInterval('PT0S')];

        $interval = new \DateInterval('PT30M');
        $interval->invert = 1;
        yield [$interval];
    }
}
