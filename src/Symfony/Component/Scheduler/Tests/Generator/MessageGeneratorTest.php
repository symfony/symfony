<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\Generator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Lock;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\Exception\RuntimeException;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Component\Scheduler\Trigger\MessageProviderInterface;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

class MessageGeneratorTest extends TestCase
{
    #[DataProvider('messagesProvider')]
    public function testGetMessagesFromSchedule(string $startTime, array $runs, array $schedule)
    {
        $clock = new MockClock(self::makeDateTime($startTime));

        foreach ($schedule as $i => $s) {
            if (\is_array($s)) {
                $schedule[$i] = $this->createMessage(...$s);
            }
        }
        $schedule = (new Schedule())->add(...$schedule);
        $schedule->stateful(new ArrayAdapter());

        $scheduler = new MessageGenerator($schedule, 'dummy', $clock);

        // Warmup. The first run always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        foreach ($runs as $time => $expected) {
            $clock->modify($time);
            $this->assertSame($expected, iterator_to_array($scheduler->getMessages(), false));
        }
    }

    #[DataProvider('messagesProvider')]
    public function testGetMessagesFromScheduleProvider(string $startTime, array $runs, array $schedule)
    {
        $clock = new MockClock(self::makeDateTime($startTime));

        foreach ($schedule as $i => $s) {
            if (\is_array($s)) {
                $schedule[$i] = $this->createMessage(...$s);
            }
        }

        $scheduleProvider = new class($schedule) implements ScheduleProviderInterface {
            public function __construct(private readonly array $schedule)
            {
            }

            public function getSchedule(): Schedule
            {
                $schedule = (new Schedule())->add(...$this->schedule);
                $schedule->stateful(new ArrayAdapter());

                return $schedule;
            }
        };

        $scheduler = new MessageGenerator($scheduleProvider, 'dummy', $clock);

        // Warmup. The first run always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        foreach ($runs as $time => $expected) {
            $clock->modify($time);
            $this->assertSame($expected, iterator_to_array($scheduler->getMessages(), false));
        }
    }

    public function testGetMessagesFromScheduleProviderWithRestart()
    {
        $first = (object) ['id' => 'first'];
        $startTime = '22:12:00';
        $runs = [
            '22:12:00' => [],
            '22:12:01' => [],
            '22:13:00' => [$first],
            '22:13:01' => [],
        ];
        $schedule = [[$first, '22:13:00', '22:14:00']];

        $clock = new MockClock(self::makeDateTime($startTime));

        foreach ($schedule as $i => $s) {
            if (\is_array($s)) {
                $schedule[$i] = $this->createMessage(...$s);
            }
        }

        $scheduleProvider = new class($schedule) implements ScheduleProviderInterface {
            private Schedule $schedule;

            public function __construct(array $schedule)
            {
                $this->schedule = (new Schedule())->add(...$schedule);
                $this->schedule->stateful(new ArrayAdapter());
            }

            public function getSchedule(): Schedule
            {
                return $this->schedule;
            }

            public function add(RecurringMessage $message): self
            {
                $this->schedule->add($message);

                return $this;
            }
        };

        $scheduler = new MessageGenerator($scheduleProvider, 'dummy', $clock);

        // Warmup. The first run always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        $toAdd = (object) ['id' => 'added-after-start'];

        foreach ($runs as $time => $expected) {
            $clock->modify($time);
            $this->assertSame($expected, iterator_to_array($scheduler->getMessages(), false));
        }

        $scheduleProvider->add($this->createMessage($toAdd, '22:13:10', '22:13:11'));

        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(9);
        $this->assertSame([$toAdd], iterator_to_array($scheduler->getMessages(), false));
    }

    public function testYieldedContext()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));

        $message = $this->createMessage((object) ['id' => 'message'], '22:13:00', '22:14:00', '22:16:00');
        $schedule = (new Schedule())->add($message);
        $schedule->stateful(new ArrayAdapter());

        $scheduler = new MessageGenerator($schedule, 'dummy', $clock);

        // Warmup. The first run is alw ays returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(2 * 60 + 10);
        $iterator = $scheduler->getMessages();

        $this->assertInstanceOf(MessageContext::class, $context = $iterator->key());
        $this->assertSame($message->getTrigger(), $context->trigger);
        $this->assertEquals(self::makeDateTime('22:13:00'), $context->triggeredAt);
        $this->assertEquals(self::makeDateTime('22:14:00'), $context->nextTriggerAt);

        $iterator->next();
        $this->assertInstanceOf(MessageContext::class, $context = $iterator->key());
        $this->assertSame($message->getTrigger(), $context->trigger);
        $this->assertEquals(self::makeDateTime('22:14:00'), $context->triggeredAt);
        $this->assertEquals(self::makeDateTime('22:16:00'), $context->nextTriggerAt);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRunsDueAtTheSameTimeAreLeftToTheWorkerThatTookTheExpiredLock(bool $releaseBeforeResuming)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $createGenerator = static fn (Key $key) => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $first), RecurringMessage::every('1 minute', $second))->lock(new Lock($key, $store))->stateful($cache), 'dummy', $clock);

        $generator1 = $createGenerator($key1 = new Key('scheduler'));
        $generator2 = $createGenerator(new Key('scheduler'));
        $this->assertSame([], iterator_to_array($generator1->getMessages(), false));

        $clock->sleep(60);
        $messages = $generator1->getMessages();
        $this->assertSame($first, $messages->current());

        // the lock of the first worker expires while it handles the first message
        $store->delete($key1);
        $key1->reduceLifetime(0);

        $this->assertSame([$first, $second], iterator_to_array($generator2->getMessages(), false));

        if ($releaseBeforeResuming) {
            $generator2 = null;
        }
        $messages->next();
        $this->assertNull($messages->current());

        $generator1 = null;
        // the second worker restarts before the next run
        $generator2 = null;
        $clock->sleep(30);
        $this->assertSame([], iterator_to_array($createGenerator(new Key('scheduler'))->getMessages(), false));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLosingTheLockStopsTheCurrentMessageProvider(bool $releaseBeforeResuming)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $provider = new StaticMessageProvider([$first, $second], 'batch');
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $createGenerator = static fn (Key $key) => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $provider))->lock(new Lock($key, $store))->stateful($cache), 'dummy', $clock);

        $worker = $createGenerator($key = new Key('scheduler'));
        $other = $createGenerator(new Key('scheduler'));
        $this->assertSame([], iterator_to_array($worker->getMessages(), false));

        $clock->sleep(60);
        $messages = $worker->getMessages();
        $this->assertSame($first, $messages->current());

        $store->delete($key);
        $key->reduceLifetime(0);
        $this->assertSame([$first, $second], iterator_to_array($other->getMessages(), false));

        if ($releaseBeforeResuming) {
            $other = null;
        }
        $messages->next();
        $this->assertFalse($messages->valid());
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testRunThatTakesLongerThanTheLockIsNotRepeatedInTurns(int $batchSize)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $batch = \array_slice([(object) ['id' => 'first'], (object) ['id' => 'second']], 0, $batchSize);
        $next = (object) ['id' => 'next'];
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $createGenerator = static fn (Key $key) => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', new StaticMessageProvider($batch, 'batch')), RecurringMessage::every('1 minute', $next))->lock(new Lock($key, $store))->stateful($cache), 'dummy', $clock);

        $worker = $createGenerator($key = new Key('scheduler'));
        $other = $createGenerator($otherKey = new Key('scheduler'));
        $this->assertSame([], iterator_to_array($worker->getMessages(), false));

        $clock->sleep(60);
        $messages = $worker->getMessages();
        $this->assertSame($batch[0], $messages->current());

        // the lock expires, and the other worker starts the same run
        $store->delete($key);
        $key->reduceLifetime(0);
        $otherMessages = $other->getMessages();
        $this->assertSame($batch[0], $otherMessages->current());
        $messages->next();
        $this->assertFalse($messages->valid());

        // the lock expires again before the other worker is done
        $store->delete($otherKey);
        $otherKey->reduceLifetime(0);
        $this->assertSame([...\array_slice($batch, 1), $next], iterator_to_array($worker->getMessages(), false));
        $otherMessages->next();
        $this->assertFalse($otherMessages->valid());

        $worker = null;
        $this->assertSame([], iterator_to_array($other->getMessages(), false));
        $other = null;
        $this->assertSame([], iterator_to_array($createGenerator(new Key('scheduler'))->getMessages(), false));
    }

    #[TestWith([2])]
    #[TestWith([3])]
    public function testStoppingAfterLosingTheLockPreservesBatchProgress(int $sent)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $batch = [new \stdClass(), new \stdClass(), new \stdClass()];
        $provider = new StaticMessageProvider($batch, 'batch');
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $next = (object) ['id' => 'next'];
        $createGenerator = static fn (Key $key) => new MessageGenerator((new Schedule())->add(RecurringMessage::every(60, $provider), RecurringMessage::every(60, $next))->lock(new Lock($key, $store))->stateful($cache), 'dummy', $clock);

        $worker = $createGenerator($key = new Key('scheduler'));
        $this->assertSame([], iterator_to_array($worker->getMessages(), false));
        $clock->sleep(60);
        $messages = $worker->getMessages();
        $this->assertSame($batch[0], $messages->current());

        $store->delete($key);
        $key->reduceLifetime(0);
        $other = $createGenerator(new Key('scheduler'));
        for ($i = 0; $i < $sent; ++$i) {
            $this->assertSame($batch[$i], $other->getMessages()->current());
        }
        unset($other);
        unset($messages, $worker);

        $this->assertSame([...\array_slice($batch, $sent), $next], iterator_to_array($createGenerator(new Key('scheduler'))->getMessages(), false));
    }

    public function testLockIsKeptWhenTheRunsDueAtTheSameTimeTakeLongerThanItsTtl()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $batch = new StaticMessageProvider([(object) ['id' => 'second'], (object) ['id' => 'third']], 'batch');
        $lock = $this->createLockWithLifetime($lifetime, 30.0);
        $generator = new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', (object) ['id' => 'first']), RecurringMessage::every('1 minute', $batch))->lock($lock), 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(60);
        $lifetimes = [];
        foreach ($generator->getMessages() as $message) {
            // each message is handled in 20 seconds
            $lifetimes[$message->id] = $lifetime -= 20;
        }

        $this->assertSame(['first' => 10.0, 'second' => 10.0, 'third' => 10.0], $lifetimes);
    }

    public function testRunsAreLeftToTheWorkerThatTookTheLockBeforeItWasRefreshed()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $lock = $this->createLockWithLifetime($lifetime, 30.0, $taken);
        $generator = new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $first), RecurringMessage::every('1 minute', $second))->lock($lock), 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(60);
        $messages = $generator->getMessages();
        $this->assertSame($first, $messages->current());

        $lifetime -= 20;
        $taken = true;
        $messages->next();
        $this->assertFalse($messages->valid());
    }

    public function testRunsAreNotLostWhenTheLockCannotBeRefreshed()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $batch = [(object) ['id' => 'first'], (object) ['id' => 'second'], (object) ['id' => 'third']];
        $lock = $this->createLockWithLifetime($lifetime, 30.0, $taken, $failure);
        $generator = new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', new CallbackMessageProvider(static fn () => $batch)))->lock($lock), 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(60);
        $failure = new LockAcquiringException();
        $messages = [];
        try {
            foreach ($generator->getMessages() as $message) {
                $messages[] = $message;
                $lifetime -= 10;
            }
            $this->fail('The lock should not be extended until the next run.');
        } catch (LockAcquiringException) {
            $this->assertSame($batch, $messages);
        }
    }

    public function testRunIsSavedWhenNoOtherWorkerTookTheExpiredLock()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $createGenerator = static fn (Key $key) => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $first), RecurringMessage::every('1 minute', $second))->lock(new Lock($key, $store))->stateful($cache), 'dummy', $clock);

        $generator = $createGenerator($key = new Key('scheduler'));
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(60);
        $messages = $generator->getMessages();
        $this->assertSame($first, $messages->current());

        // the lock expires while the worker handles the first message, then the worker stops and restarts
        $key->reduceLifetime(0);
        $generator = $messages = null;

        $this->assertSame([$second], iterator_to_array($createGenerator(new Key('scheduler'))->getMessages(), false));
    }

    public function testCheckpointSavedInBrokenLoop()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));

        $message = $this->createMessage((object) ['id' => 'message'], '22:13:00', '22:14:00', '22:16:00');
        $schedule = (new Schedule())->add($message);

        $cache = new ArrayAdapter();
        $schedule->stateful($cache);
        $checkpoint = new Checkpoint('dummy', cache: $cache);

        $scheduler = new MessageGenerator($schedule, 'dummy', clock: $clock, checkpoint: $checkpoint);

        // Warmup. The first run is always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(60 + 10); // 22:13:10

        foreach ($scheduler->getMessages() as $message) {
            // Message is handled but loop is broken just after
            break;
        }

        $this->assertEquals(self::makeDateTime('22:13:00'), $checkpoint->time());
    }

    public function testCheckpointSavedInBigBrokenLoop()
    {
        $clock = new MockClock(self::makeDateTime('22:15:00'));

        $message = RecurringMessage::every('1 minute', (object) ['id' => 'message']);
        $schedule = (new Schedule())->add($message);

        $cache = new ArrayAdapter();
        $schedule->stateful($cache);
        $checkpoint = new Checkpoint('dummy', cache: $cache);

        $scheduler = new MessageGenerator($schedule, 'dummy', clock: $clock, checkpoint: $checkpoint);

        // Warmup. The first run always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));
        $this->assertEquals(self::makeDateTime('22:15:00'), $checkpoint->time());

        $clock->sleep(60 + 10); // 22:16:10

        $this->assertCount(1, iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(2 * 60); // 22:18:10

        $this->assertCount(2, iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(5 * 60); // 22:23:10

        $this->assertCount(5, iterator_to_array($scheduler->getMessages(), false));

        $this->assertEquals(self::makeDateTime('22:23:00'), $checkpoint->time());
    }

    public function testCheckpointSavedInBigBrokenLoopWithOnlyLastMissed()
    {
        $clock = new MockClock(self::makeDateTime('22:15:00'));

        $message = RecurringMessage::every('1 minute', (object) ['id' => 'message'], until: self::makeDateTime('22:23:00'));
        $schedule = (new Schedule())->add($message);

        $cache = new ArrayAdapter();
        $schedule->stateful($cache)->processOnlyLastMissedRun(true);
        $checkpoint = new Checkpoint('dummy', cache: $cache);

        $scheduler = new MessageGenerator($schedule, 'dummy', clock: $clock, checkpoint: $checkpoint);

        // Warmup. The first run always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));
        $this->assertEquals(self::makeDateTime('22:15:00'), $clock->now());

        $clock->sleep(60 + 10); // 22:16:10
        $this->assertCount(1, iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(2 * 60); // 22:18:10
        $this->assertCount(1, iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(5 * 60); // 22:23:10
        $this->assertCount(1, iterator_to_array($scheduler->getMessages(), false));

        $this->assertEquals(self::makeDateTime('22:23:10'), $clock->now());
    }

    #[DataProvider('provideMaxRunDelays')]
    public function testRunsDueForLongerThanTheMaxRunDelayAreSkipped(\DateInterval|string|int|null $maxRunDelay, bool $onlyLastMissed, array $expectedRunTimes)
    {
        $clock = new MockClock(self::makeDateTime('22:12:30'));
        $schedule = (new Schedule())
            ->add(RecurringMessage::every('1 minute', (object) ['id' => 'message'], self::makeDateTime('22:12:00')))
            ->stateful(new ArrayAdapter())
            ->processOnlyLastMissedRun($onlyLastMissed)
            ->maxRunDelay($maxRunDelay);
        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $getRunTimes = static function () use ($generator): array {
            $runTimes = [];
            foreach ($generator->getMessages() as $context => $message) {
                $runTimes[] = $context->triggeredAt->format('H:i');
            }

            return $runTimes;
        };

        $this->assertSame([], $getRunTimes());

        $clock->sleep(31); // 22:13:01
        $this->assertSame(['22:13'], $getRunTimes());

        $clock->sleep(10 * 60 + 44); // 22:23:45, the runs of 22:14 to 22:23 were missed
        $this->assertSame($expectedRunTimes, $getRunTimes());

        $clock->sleep(20); // 22:24:05
        $this->assertSame(['22:24'], $getRunTimes());
    }

    public static function provideMaxRunDelays(): iterable
    {
        $allMissedRuns = ['22:14', '22:15', '22:16', '22:17', '22:18', '22:19', '22:20', '22:21', '22:22', '22:23'];

        yield 'no maximum delay' => [null, false, $allMissedRuns];
        yield 'relative date string' => ['3 minutes', false, ['22:21', '22:22', '22:23']];
        yield 'date interval' => [new \DateInterval('PT3M'), false, ['22:21', '22:22', '22:23']];
        yield 'number of seconds' => [60, false, ['22:23']];
        yield 'every missed run is too old' => [30, false, []];
        yield 'longer than the outage' => ['1 hour', false, $allMissedRuns];
        yield 'with only the last missed run' => ['3 minutes', true, ['22:23']];
        yield 'with only the last missed run, which is too old' => [30, true, []];
    }

    public function testMaxRunDelayIsCheckedWhenTheRunWouldStart()
    {
        $clock = new MockClock(self::makeDateTime('22:12:30'));
        $slow = (object) ['id' => 'slow'];
        $digest = (object) ['id' => 'digest'];
        $schedule = (new Schedule())
            ->add(RecurringMessage::every('1 hour', $slow, self::makeDateTime('22:13:00')), RecurringMessage::every('1 hour', $digest, self::makeDateTime('22:13:00')))
            ->maxRunDelay('30 minutes');
        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(31); // 22:13:01
        $started = [];
        foreach ($generator->getMessages() as $message) {
            $started[] = $message;
            $clock->sleep(3600);
        }

        $this->assertSame([$slow], $started);
    }

    public function testARunSkippedBecauseOfTheMaxRunDelayIsNotStartedAfterARestart()
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock(self::makeDateTime('07:59:30'));
        $createGenerator = static fn (?string $maxRunDelay) => new MessageGenerator((new Schedule())
            ->add(RecurringMessage::cron('0 8 * * *', (object) ['id' => 'digest'], 'UTC'))
            ->stateful($cache)
            ->maxRunDelay($maxRunDelay), 'dummy', $clock);

        $this->assertSame([], iterator_to_array($createGenerator('30 minutes')->getMessages(), false));

        $clock->sleep(3660); // 09:00:30, the run of 08:00 is more than 30 minutes late
        $this->assertSame([], iterator_to_array($createGenerator('30 minutes')->getMessages(), false));

        $clock->sleep(120); // 09:02:30, a worker restarts without the limit
        $this->assertSame([], iterator_to_array($createGenerator(null)->getMessages(), false));

        $clock->sleep(82680); // 08:00:30 the next day
        $this->assertCount(1, iterator_to_array($createGenerator(null)->getMessages(), false));
    }

    public function testARunThatStartedIsNotSkippedAfterARestart()
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock(self::makeDateTime('07:59:30'));
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $createGenerator = static fn () => new MessageGenerator((new Schedule())
            ->add(RecurringMessage::cron('0 8 * * *', new StaticMessageProvider([$first, $second], 'digest'), 'UTC'))
            ->stateful($cache)
            ->maxRunDelay('30 minutes'), 'dummy', $clock);

        $this->assertSame([], iterator_to_array($createGenerator()->getMessages(), false));

        $clock->sleep(60); // 08:00:30
        $messages = $createGenerator()->getMessages();
        $this->assertSame($first, $messages->current());

        // the worker stops after the first message, which took one hour
        $clock->sleep(3600);
        unset($messages);

        $this->assertSame([$second], iterator_to_array($createGenerator()->getMessages(), false));
    }

    public function testARunThatStartedIsNotSkippedAfterLosingTheLock()
    {
        $clock = new MockClock(self::makeDateTime('07:59:30'));
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $createGenerator = static fn (Key $key) => new MessageGenerator((new Schedule())
            ->add(RecurringMessage::cron('0 8 * * *', new StaticMessageProvider([$first, $second], 'digest'), 'UTC'))
            ->lock(new Lock($key, $store))
            ->stateful($cache)
            ->maxRunDelay('30 minutes'), 'dummy', $clock);

        $worker = $createGenerator($key = new Key('scheduler'));
        $other = $createGenerator($otherKey = new Key('scheduler'));
        $this->assertSame([], iterator_to_array($worker->getMessages(), false));

        $clock->sleep(60); // 08:00:30
        $messages = $worker->getMessages();
        $this->assertSame($first, $messages->current());

        // the lock expires, and the other worker starts the same run
        $store->delete($key);
        $key->reduceLifetime(0);
        $otherMessages = $other->getMessages();
        $this->assertSame($first, $otherMessages->current());
        $messages->next();
        $this->assertFalse($messages->valid());

        // the lock expires again one hour later, before the other worker is done
        $clock->sleep(3600);
        $store->delete($otherKey);
        $otherKey->reduceLifetime(0);

        $this->assertSame([$second], iterator_to_array($worker->getMessages(), false));
    }

    public function testMaxRunDelayIsElapsedTimeWhenTheClocksGoBack()
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $start = (new \DateTimeImmutable('2026-10-25 00:40:00', new \DateTimeZone('UTC')))->setTimezone($paris); // 02:40 CEST
        $clock = new MockClock($start);
        $schedule = (new Schedule())
            ->add(RecurringMessage::every('5 minutes', (object) ['id' => 'message'], $start))
            ->maxRunDelay('30 minutes');
        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(80 * 60); // 03:00 CET, the runs of 02:45 CEST to 02:25 CET are more than 30 minutes late
        $runTimes = [];
        foreach ($generator->getMessages() as $context => $message) {
            $runTimes[] = $context->triggeredAt->setTimezone(new \DateTimeZone('UTC'))->format('H:i');
        }

        $this->assertSame(['01:30', '01:35', '01:40', '01:45', '01:50', '01:55', '02:00'], $runTimes);
    }

    public function testOnlyLastMissedRunIsProcessedByANewGeneratorAfterARecordedRun()
    {
        $clock = new MockClock(self::makeDateTime('22:12:30'));
        $cache = new ArrayAdapter();
        $createGenerator = static fn () => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', (object) ['id' => 'message'], self::makeDateTime('22:12:00')))->stateful($cache)->processOnlyLastMissedRun(true), 'dummy', $clock);
        $getRunTimes = static function (MessageGenerator $generator): array {
            $runTimes = [];
            foreach ($generator->getMessages() as $context => $message) {
                $runTimes[] = $context->triggeredAt->format('H:i');
            }

            return $runTimes;
        };

        $generator = $createGenerator();
        $this->assertSame([], $getRunTimes($generator));
        $clock->sleep(31);
        $this->assertSame(['22:13'], $getRunTimes($generator));

        $clock->sleep(60);
        $this->assertSame(['22:14'], $getRunTimes($createGenerator()));

        $clock->sleep(3 * 60);
        $generator = $createGenerator();
        $this->assertSame(['22:17'], $getRunTimes($generator));

        $clock->sleep(3 * 60);
        $this->assertSame(['22:20'], $getRunTimes($generator));

        $clock->sleep(10);
        $this->assertSame([], $getRunTimes($createGenerator()));
    }

    public function testScheduleChangeKeepsPendingMessagesAtTheSameTime()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $schedule = (new Schedule())->add(RecurringMessage::every(30, $first = (object) ['id' => 1]), RecurringMessage::every(30, $second = (object) ['id' => 2]));
        $generator = new MessageGenerator($schedule, 'test', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(30);
        foreach ($generator->getMessages() as $message) {
            $this->assertSame($first, $message);
            break;
        }

        $schedule->add(RecurringMessage::every(30, (object) ['id' => 3]));
        $this->assertSame([$second], iterator_to_array($generator->getMessages(), false));
    }

    public function testScheduleChangeKeepsPendingMessagesWhenTheLockIsBusy()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $store = new InMemoryStore();
        $schedule = (new Schedule())->lock(new Lock($key = new Key('scheduler'), $store))->stateful(new ArrayAdapter());
        $schedule->add(RecurringMessage::every(30, $first = (object) ['id' => 1]), RecurringMessage::every(30, $second = (object) ['id' => 2]), RecurringMessage::every(30, $third = (object) ['id' => 3]));
        $generator = new MessageGenerator($schedule, 'test', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(30);
        $this->assertSame($first, $generator->getMessages()->current());
        $schedule->add(RecurringMessage::every(30, (object) ['id' => 4]));

        $store->delete($key);
        $key->reduceLifetime(0);
        $other = new Lock(new Key('scheduler'), $store);
        $this->assertTrue($other->acquire());
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $other->release();

        $this->assertSame([$second, $third], iterator_to_array($generator->getMessages(), false));
    }

    public function testScheduleChangeKeepsMessagesLeftByAnotherWorker()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $store = new InMemoryStore();
        $first = (object) ['id' => 1];
        $second = (object) ['id' => 2];
        $createSchedule = static fn (Key $key) => (new Schedule())->add(RecurringMessage::every(30, $first), RecurringMessage::every(30, $second))->lock(new Lock($key, $store))->stateful($cache);

        $worker = new MessageGenerator($schedule = $createSchedule($key = new Key('scheduler')), 'dummy', $clock);
        $this->assertSame([], iterator_to_array($worker->getMessages(), false));
        $store->delete($key);
        $key->reduceLifetime(0);

        $clock->sleep(30);
        $other = new MessageGenerator($createSchedule($otherKey = new Key('scheduler')), 'dummy', $clock);
        $this->assertSame([$first, $second], iterator_to_array($other->getMessages(), false));
        $clock->sleep(30);
        $this->assertSame($first, $other->getMessages()->current());
        $store->delete($otherKey);

        $schedule->add(RecurringMessage::every(30, (object) ['id' => 3]));
        $this->assertSame([$second], iterator_to_array($worker->getMessages(), false));
    }

    public function testRemovingAMessageKeepsPendingMessagesAtTheSameTime()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $schedule = (new Schedule())->add(
            $recurringMessage = RecurringMessage::every(30, $first = (object) ['id' => 1]),
            RecurringMessage::every(30, $second = (object) ['id' => 2]),
            RecurringMessage::every(30, $third = (object) ['id' => 3]),
        );
        $generator = new MessageGenerator($schedule, 'test', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(30);
        foreach ($generator->getMessages() as $message) {
            $this->assertSame($first, $message);
            break;
        }

        $schedule->remove($recurringMessage);
        $this->assertSame([$second, $third], iterator_to_array($generator->getMessages(), false));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testInterruptedStaticBatchResumesAtTheNextMessage(bool $restart)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $batch = [2 => new \stdClass(), 4 => new \stdClass(), 6 => new \stdClass()];
        $schedule = (new Schedule())->stateful(new ArrayAdapter())->add(RecurringMessage::every(60, new StaticMessageProvider($batch, 'batch')));
        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);

        foreach ($batch as $message) {
            $this->assertSame($message, $generator->getMessages()->current());
            if ($restart) {
                $generator = new MessageGenerator($schedule, 'dummy', $clock);
            }
        }

        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);
        $this->assertSame(array_values($batch), iterator_to_array($generator->getMessages(), false));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testProviderFailureBeforeTheFirstMessageLeavesTheRunPending(bool $restart)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $first = (object) ['id' => 1];
        $provider = new class implements MessageProviderInterface {
            private bool $failed = false;

            public function getId(): string
            {
                return 'provider';
            }

            public function getMessages(MessageContext $context): iterable
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('Provider failed.');
                }

                yield $context->triggeredAt;
            }
        };
        $last = (object) ['id' => 2];
        $generator = $this->createGenerator($clock, $cache, $first, $provider, $last);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);
        $due = $clock->now();
        $messages = [];

        try {
            foreach ($generator->getMessages() as $message) {
                $messages[] = $message;
            }
            $this->fail('The provider should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Provider failed.', $e->getMessage());
        }
        $this->assertSame([$first, $last], $messages);

        if ($restart) {
            $generator = $this->createGenerator($clock, $cache, $first, $provider, $last);
        }
        $clock->sleep(1);
        $this->assertEquals([$due], iterator_to_array($generator->getMessages(), false));
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
    }

    public function testFailingProviderDoesNotBlockLaterRunsAfterRestart()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $failure = new \RuntimeException('Provider failed.');
        $provider = $this->createStub(MessageProviderInterface::class);
        $provider->method('getId')->willReturn('provider');
        $provider->method('getMessages')->willThrowException($failure);
        $message = new \stdClass();
        $generator = $this->createGenerator($clock, $cache, $provider, $message);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        foreach ([60 => ['22:13'], 120 => ['22:14', '22:15']] as $seconds => $expectedTimes) {
            $clock->sleep($seconds);
            $times = [];
            try {
                foreach ($generator->getMessages() as $context => $sent) {
                    $this->assertSame($message, $sent);
                    $times[] = $context->triggeredAt->format('H:i');
                }
                $this->fail('The provider should have failed.');
            } catch (\RuntimeException $e) {
                $this->assertSame($failure, $e);
            }

            $this->assertSame($expectedTimes, $times);
            $generator = $this->createGenerator($clock, $cache, $provider, $message);
        }
    }

    public function testRunIsSkippedWhenItsProviderFailsAgainAfterRestart()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $provider = $this->createStub(MessageProviderInterface::class);
        $provider->method('getId')->willReturn('provider');
        $provider->method('getMessages')->willThrowException(new \RuntimeException('Provider failed.'));
        $this->assertSame([], iterator_to_array($this->createGenerator($clock, $cache, $provider)->getMessages(), false));
        $clock->sleep(60);
        $failures = 0;

        for ($i = 0; $i < 4; ++$i) {
            try {
                iterator_to_array($this->createGenerator($clock, $cache, $provider)->getMessages(), false);
            } catch (\RuntimeException) {
                ++$failures;
            }
            $clock->sleep(1);
        }

        $this->assertSame(2, $failures);
    }

    public function testRestartWithReorderedMessagesSkipsAllCompletedRuns()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $a = (object) ['id' => 1];
        $b = (object) ['id' => 2];
        $c = (object) ['id' => 3];

        $generator = $this->createGenerator($clock, $cache, $a, $b, $c);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);
        $this->assertSame($a, $generator->getMessages()->current());
        $this->assertSame($b, $this->createGenerator($clock, $cache, $b, $a, $c)->getMessages()->current());
        $this->assertSame([$c], iterator_to_array($this->createGenerator($clock, $cache, $c, $b, $a)->getMessages(), false));
    }

    public function testRestartWithNewMessagesDoesNotRepeatTheLastRuns()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $a = (object) ['id' => 1];
        $b = (object) ['id' => 2];
        $first = (object) ['id' => 3];
        $last = (object) ['id' => 4];

        $generator = $this->createGenerator($clock, $cache, $a, $b);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);
        $this->assertSame([$a, $b], iterator_to_array($generator->getMessages(), false));

        $clock->sleep(10);
        $generator = $this->createGenerator($clock, $cache, $first, $a, $b, $last);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(50);
        $this->assertSame([$first, $a, $b, $last], iterator_to_array($generator->getMessages(), false));
    }

    public function testRestartDoesNotLoseARunWithJitter()
    {
        for ($i = 0; $i < 20; ++$i) {
            $clock = new MockClock(self::makeDateTime('22:12:00'));
            $cache = new ArrayAdapter();
            $jittered = (object) ['id' => $i];
            $createGenerator = static fn () => new MessageGenerator((new Schedule())
                ->add(RecurringMessage::every('1 hour', $jittered, self::makeDateTime('22:13:00'))->withJitter(300), RecurringMessage::every(10, (object) ['id' => 'other']))
                ->stateful($cache), 'dummy', $clock);

            $runs = 0;
            // the run is planned at 22:13:00 and must be done until 22:18:00
            foreach ([0, 70, 30, 240, 60] as $seconds) {
                $clock->sleep($seconds);
                foreach ($createGenerator()->getMessages() as $message) {
                    $runs += $message === $jittered;
                }
            }

            $this->assertSame(1, $runs);
        }
    }

    public function testRestartDoesNotRepeatARunWithJitter()
    {
        for ($i = 0; $i < 50; ++$i) {
            $clock = new MockClock(self::makeDateTime('22:12:00'));
            $cache = new ArrayAdapter();
            $message = (object) ['id' => $i];
            $createGenerator = static fn () => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 hour', $message, self::makeDateTime('22:13:00'))->withJitter(1))->stateful($cache), 'dummy', $clock);

            $generator = $createGenerator();
            $this->assertSame([], iterator_to_array($generator->getMessages(), false));
            $clock->sleep(61);
            $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));

            $clock->sleep(60);
            $this->assertSame([], iterator_to_array($createGenerator()->getMessages(), false));
        }
    }

    public function testInterruptedRunResumesFromAnIndexOnlyCheckpoint()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $a = (object) ['id' => 1];
        $b = (object) ['id' => 2];
        $c = (object) ['id' => 3];
        $checkpoint = new Checkpoint('scheduler_checkpoint_dummy', null, $cache);
        $checkpoint->acquire($clock->now());
        $clock->sleep(60);
        $checkpoint->save($clock->now(), 0);

        $this->assertSame($b, $this->createGenerator($clock, $cache, $a, $b, $c)->getMessages()->current());
        $this->assertSame([$c], iterator_to_array($this->createGenerator($clock, $cache, $a, $b, $c)->getMessages(), false));
    }

    public function testWorkerTakingOverDoesTheRunsLeftAtTheCheckpoint()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $a = (object) ['id' => 1];
        $b = (object) ['id' => 2];

        $worker = $this->createGenerator($clock, $cache, $a, $b);
        $otherWorker = $this->createGenerator($clock, $cache, $a, $b);
        $this->assertSame([], iterator_to_array($worker->getMessages(), false));
        $this->assertSame([], iterator_to_array($otherWorker->getMessages(), false));

        $clock->sleep(60);
        $this->assertSame([$a, $b], iterator_to_array($worker->getMessages(), false));
        $clock->sleep(60);
        $this->assertSame($a, $worker->getMessages()->current());
        $this->assertSame([$b], iterator_to_array($otherWorker->getMessages(), false));
    }

    public function testCheckpointWithMultipleRecurringMessagesAtSameTriggerTime()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));

        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $cache = new ArrayAdapter();

        // First MessageGenerator instance: simulates the first messenger:consume process.
        $schedule1 = (new Schedule())->add(
            RecurringMessage::every('30 seconds', $first),
            RecurringMessage::every('30 seconds', $second),
        );
        $schedule1->stateful($cache);
        $scheduler1 = new MessageGenerator($schedule1, 'dummy', clock: $clock, checkpoint: new Checkpoint('dummy', cache: $cache));

        // Warmup.
        $this->assertSame([], iterator_to_array($scheduler1->getMessages(), false));

        // Both messages are due at 22:12:30; the consumer stops after yielding only the
        // first (mimics "messenger:consume --limit 1" or any early loop break).
        $clock->sleep(30);
        $yielded = [];
        foreach ($scheduler1->getMessages() as $message) {
            $yielded[] = $message;
            break;
        }
        $this->assertSame([$first], $yielded);

        // Next messenger:consume process: same checkpoint cache, fresh in-memory state.
        $schedule2 = (new Schedule())->add(
            RecurringMessage::every('30 seconds', $first),
            RecurringMessage::every('30 seconds', $second),
        );
        $schedule2->stateful($cache);
        $scheduler2 = new MessageGenerator($schedule2, 'dummy', clock: $clock, checkpoint: new Checkpoint('dummy', cache: $cache));

        // The "second" message at 22:12:30 was never yielded. It must be picked up now
        // instead of being silently dropped to the next interval at 22:13:00.
        $this->assertSame([$second], iterator_to_array($scheduler2->getMessages(), false));
    }

    #[TestWith(['readonly'])]
    #[TestWith(['dead'])]
    public function testNothingIsDispatchedWhileStateCannotBeSaved(string $failure)
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new class extends ArrayAdapter {
            public ?string $failure = null;

            public function getItem(mixed $key): CacheItem
            {
                return 'dead' === $this->failure ? (new ArrayAdapter())->getItem($key) : parent::getItem($key);
            }

            public function save(CacheItemInterface $item): bool
            {
                return null === $this->failure && parent::save($item);
            }
        };
        $message = (object) ['id' => 'message'];
        $createGenerator = static fn () => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $message))->stateful($cache), 'dummy', $clock);

        $generator = $createGenerator();
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60.5);
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));

        // readonly: the cache still serves the last saved state, dead: it cannot be read either
        $cache->failure = $failure;

        // The worker dies and gets restarted over and over while the cache cannot save the state
        for ($i = 0; $i < 3; ++$i) {
            $clock->sleep(60);
            $dispatched = [];
            try {
                foreach ($generator->getMessages() as $dispatchedMessage) {
                    $dispatched[] = $dispatchedMessage;
                }
                $this->fail('The generator must fail while the state cannot be saved.');
            } catch (RuntimeException) {
                $this->assertSame([], $dispatched);
            }
            $generator = $createGenerator();
        }

        // Once the state can be saved again, the missed runs are dispatched once
        $cache->failure = null;
        $this->assertSame([$message, $message, $message], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));
    }

    public function testRunIsDispatchedAgainWhenStateCannotBeSavedAfterDispatching()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new class extends ArrayAdapter {
            /** @var list<bool> */
            public array $saveResults = [];

            public function save(CacheItemInterface $item): bool
            {
                return (array_shift($this->saveResults) ?? true) && parent::save($item);
            }
        };
        $message = (object) ['id' => 'message'];
        $createGenerator = static fn () => new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $message))->stateful($cache), 'dummy', $clock);
        $dispatched = [];
        $consumeUntilFailure = function (MessageGenerator $generator) use (&$dispatched) {
            try {
                foreach ($generator->getMessages() as $dispatchedMessage) {
                    $dispatched[] = $dispatchedMessage;
                }
                $this->fail('The generator must fail when the state cannot be saved.');
            } catch (RuntimeException) {
            }
        };

        $generator = $createGenerator();
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60.5);

        // The save in acquire() succeeds, the one after the dispatched message fails: the run
        // was dispatched but not recorded
        $cache->saveResults = [true, false];
        $consumeUntilFailure($generator);
        $this->assertSame([$message], $dispatched);

        // A flapping cache lets the restarted worker load the outdated state and dispatch the
        // run again before failing again
        $cache->saveResults = [true, false];
        $consumeUntilFailure($createGenerator());
        $this->assertSame([$message, $message], $dispatched);

        // A cache that keeps failing stops the restarted workers before they dispatch anything
        for ($i = 0; $i < 3; ++$i) {
            $cache->saveResults = [false];
            $consumeUntilFailure($createGenerator());
            $this->assertSame([$message, $message], $dispatched);
            $clock->sleep(60);
        }
    }

    public function testRunIsDispatchedWhenStateIsLostWhileWorkerIsRunning()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));
        $cache = new ArrayAdapter();
        $message = (object) ['id' => 'message'];
        $generator = new MessageGenerator((new Schedule())->add(RecurringMessage::every('1 minute', $message))->stateful($cache), 'dummy', $clock);

        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60.5);
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));

        $cache->clear();
        $clock->sleep(60);
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(60);
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));
    }

    public function testCronWithoutTimezoneKeepsTheClockTimezoneAfterARestart()
    {
        $clock = new MockClock('2026-11-09 00:00:00', 'UTC');
        $cache = new ArrayAdapter();
        $nightly = (object) ['id' => 'nightly'];
        $newYork = (object) ['id' => 'new_york'];
        $schedule = (new Schedule())->add(RecurringMessage::cron('0 2 * * *', $nightly), RecurringMessage::cron('0 9 * * *', $newYork, 'America/New_York'))->stateful($cache);

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->modify('2026-11-09 02:00:30');
        $this->assertSame([$nightly], iterator_to_array($generator->getMessages(), false));
        $clock->modify('2026-11-09 14:00:30');
        $this->assertSame([$newYork], iterator_to_array($generator->getMessages(), false));

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $clock->modify('2026-11-10 02:00:30');
        $this->assertSame([$nightly], iterator_to_array($generator->getMessages(), false));
    }

    public function testMessageAddedAtRuntimeStartsFromNow()
    {
        $clock = new MockClock('2026-11-09 08:00:00', 'UTC');
        $daily = (object) ['id' => 'daily'];
        $everyFiveMinutes = (object) ['id' => 'every_five_minutes'];
        $schedule = (new Schedule())->add(RecurringMessage::cron('0 0 * * *', $daily));

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:00:30');
        $schedule->add(RecurringMessage::cron('*/5 * * * *', $everyFiveMinutes));
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:05:30');
        $this->assertSame([$everyFiveMinutes], iterator_to_array($generator->getMessages(), false));
    }

    public function testMessageAddedAtRuntimeStillStartsFromWhenItWasAddedAfterTheScheduleChangesAgain()
    {
        $clock = new MockClock('2026-11-09 08:00:00', 'UTC');
        $daily = (object) ['id' => 'daily'];
        $everyFiveMinutes = (object) ['id' => 'every_five_minutes'];
        $hourly = (object) ['id' => 'hourly'];
        $schedule = (new Schedule())->add(RecurringMessage::cron('0 0 * * *', $daily));

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:00:30');
        $schedule->add(RecurringMessage::cron('*/5 * * * *', $everyFiveMinutes));
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:02:30');
        $schedule->add(RecurringMessage::cron('0 * * * *', $hourly));
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:05:30');
        $this->assertSame([$everyFiveMinutes], iterator_to_array($generator->getMessages(), false));
    }

    public function testMessageAddedAtRuntimeDoesNotRunAgainWhenTheScheduleIsRebuiltInAnotherOrder()
    {
        $clock = new MockClock('2026-11-09 08:00:00', 'UTC');
        $daily = RecurringMessage::cron('0 0 * * *', (object) ['id' => 'daily']);
        $hourly = RecurringMessage::cron('0 * * * *', (object) ['id' => 'hourly']);
        $everyFiveMinutes = RecurringMessage::cron('*/5 * * * *', $message = (object) ['id' => 'every_five_minutes']);
        $schedule = (new Schedule())->add($daily);

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:00:30');
        $schedule->add($everyFiveMinutes);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:05:30');
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:06:30');
        $schedule->clear()->add($hourly, $daily, $everyFiveMinutes);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));

        $clock->modify('2026-11-09 12:10:30');
        $this->assertSame([$message], iterator_to_array($generator->getMessages(), false));
    }

    public function testThrowsWhenTriggerDoesNotMoveTheRunDateForward()
    {
        $clock = new MockClock(self::makeDateTime('22:12:00'));

        $trigger = $this->createStub(TriggerInterface::class);
        $trigger->method('__toString')->willReturn('frozen');
        $trigger->method('getNextRunDate')->willReturn(self::makeDateTime('22:13:00'));

        $schedule = (new Schedule())->add(RecurringMessage::trigger($trigger, (object) []));
        $schedule->stateful(new ArrayAdapter());

        $scheduler = new MessageGenerator($schedule, 'dummy', $clock);

        // Warmup. The first run always returns nothing.
        $this->assertSame([], iterator_to_array($scheduler->getMessages(), false));

        $clock->sleep(2 * 60);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "frozen" trigger does not move the run date forward.');

        iterator_to_array($scheduler->getMessages(), false);
    }

    public function testRestartAfterARunWhenTheClocksGoForward()
    {
        $clock = new MockClock('2027-03-28 01:50:00', 'Europe/Paris');
        $nightly = (object) ['id' => 'nightly'];
        $later = (object) ['id' => 'later'];
        $schedule = (new Schedule())->add(RecurringMessage::cron('0 3 * * *', $nightly), RecurringMessage::cron('30 3 * * *', $later))->stateful(new ArrayAdapter());

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $this->assertSame([], iterator_to_array($generator->getMessages(), false));
        $clock->sleep(630); // 03:00:30 CEST, 02:00 does not exist on that day
        $this->assertSame([$nightly], iterator_to_array($generator->getMessages(), false));

        $generator = new MessageGenerator($schedule, 'dummy', $clock);
        $clock->sleep(1800);
        $this->assertSame([$later], iterator_to_array($generator->getMessages(), false));
    }

    public static function messagesProvider(): \Generator
    {
        $first = (object) ['id' => 'first'];
        $second = (object) ['id' => 'second'];
        $third = (object) ['id' => 'third'];

        yield 'first' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:12:00' => [],
                '22:12:01' => [],
                '22:13:00' => [$first],
                '22:13:01' => [],
            ],
            'schedule' => [[$first, '22:13:00', '22:14:00']],
        ];

        yield 'microseconds' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:12:59.999999' => [],
                '22:13:00' => [$first],
                '22:13:01' => [],
            ],
            'schedule' => [[$first, '22:13:00', '22:14:00', '22:15:00']],
        ];

        yield 'skipped' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:14:01' => [$first, $first],
            ],
            'schedule' => [[$first, '22:13:00', '22:14:00', '22:15:00']],
        ];

        yield 'sequence' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:12:59' => [],
                '22:13:00' => [$first],
                '22:13:01' => [],
                '22:13:59' => [],
                '22:14:00' => [$first],
                '22:14:01' => [],
            ],
            'schedule' => [[$first, '22:13:00', '22:14:00', '22:15:00']],
        ];

        yield 'concurrency' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:12:00.555' => [],
                '22:13:01.555' => [$third, $first, $first, $second, $first],
                '22:13:02.000' => [$first],
                '22:13:02.555' => [],
            ],
            'schedule' => [
                [$first, '22:12:59', '22:13:00', '22:13:01', '22:13:02', '22:13:03'],
                [$second, '22:13:00', '22:14:00'],
                [$third, '22:12:30', '22:13:30'],
            ],
        ];

        yield 'parallel' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:12:59' => [],
                '22:13:59' => [$first, $second],
                '22:14:00' => [$first, $second],
                '22:14:01' => [],
            ],
            'schedule' => [
                [$first, '22:13:00', '22:14:00', '22:15:00'],
                [$second, '22:13:00', '22:14:00', '22:15:00'],
            ],
        ];

        yield 'past' => [
            'startTime' => '22:12:00',
            'runs' => [
                '22:12:01' => [],
            ],
            'schedule' => [
                RecurringMessage::trigger(new class implements TriggerInterface {
                    public function __toString(): string
                    {
                        return 'foo';
                    }

                    public function getNextRunDate(\DateTimeImmutable $run): ?\DateTimeImmutable
                    {
                        return null;
                    }
                }, (object) []),
            ],
        ];
    }

    private function createGenerator(MockClock $clock, ArrayAdapter $cache, object ...$messages): MessageGenerator
    {
        $schedule = (new Schedule())->stateful($cache);
        foreach ($messages as $message) {
            $schedule->add(RecurringMessage::every(60, $message));
        }

        return new MessageGenerator($schedule, 'dummy', $clock);
    }

    private function createMessage(object $message, string ...$runs): RecurringMessage
    {
        $runs = \array_map(static fn ($time) => self::makeDateTime($time), $runs);
        sort($runs);

        $ticks = [self::makeDateTime(''), 0];
        $trigger = $this->createStub(TriggerInterface::class);
        $trigger
            ->method('getNextRunDate')
            ->willReturnCallback(function (\DateTimeImmutable $lastTick) use ($runs, &$ticks): \DateTimeImmutable {
                [$tick, $count] = $ticks;
                if ($lastTick > $tick) {
                    $ticks = [$lastTick, 1];
                } elseif ($lastTick == $tick && $count < 2) {
                    $ticks = [$lastTick, ++$count];
                } else {
                    $this->fail(\sprintf('Invalid tick %s', $lastTick->format(\DateTimeImmutable::RFC3339_EXTENDED)));
                }

                foreach ($runs as $run) {
                    if ($lastTick < $run) {
                        return $run;
                    }
                }

                $this->fail(\sprintf('There is no next run for tick %s', $lastTick->format(\DateTimeImmutable::RFC3339_EXTENDED)));
            });

        return RecurringMessage::trigger($trigger, $message);
    }

    private function createLockWithLifetime(?float &$lifetime, float $ttl, ?bool &$taken = null, ?\Exception &$failure = null): LockInterface
    {
        $lock = $this->createStub(LockInterface::class);
        $lock->method('acquire')->willReturnCallback(static function () use (&$lifetime, $ttl, &$taken) {
            if ($taken) {
                return false;
            }
            $lifetime = $ttl;

            return true;
        });
        $lock->method('refresh')->willReturnCallback(static function (?float $newTtl = null) use (&$lifetime, $ttl, &$taken, &$failure) {
            if ($taken) {
                throw new LockConflictedException();
            }
            if ($failure) {
                throw $failure;
            }
            $lifetime = $newTtl ?? $ttl;
        });
        $lock->method('isExpired')->willReturnCallback(static function () use (&$lifetime) { return $lifetime <= 0; });
        $lock->method('getRemainingLifetime')->willReturnCallback(static function () use (&$lifetime) { return $lifetime; });

        return $lock;
    }

    private static function makeDateTime(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2020-02-20T'.$time, new \DateTimeZone('UTC'));
    }
}
