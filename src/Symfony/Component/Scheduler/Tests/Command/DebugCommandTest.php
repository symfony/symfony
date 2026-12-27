<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Command\DebugCommand;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @author Max Beckers <beckers.maximilian@gmail.com>
 */
class DebugCommandTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testJsonOutput()
    {
        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['default' => Schedule::class, 'empty' => Schedule::class]);
        $schedules->method('get')->willReturnMap([
            ['default', (new Schedule())->add(
                RecurringMessage::trigger(new CallbackTrigger(static fn () => null, "<info>d\xE9/done</info>"), new \stdClass()),
                RecurringMessage::every('1 minute', new \stdClass()),
            )],
            ['empty', new Schedule()],
        ]);
        $tester = new CommandTester(new DebugCommand($schedules));

        $this->assertSame(0, $tester->execute(['--format' => 'json', '--date' => '2025-01-01T00:00:00.250000+00:00', '--all' => true, '--sort' => true], ['decorated' => true]));
        $this->assertSame(['schedules' => [
            ['name' => 'default', 'messages' => [
                ['trigger' => "<info>d\u{FFFD}/done</info>", 'provider' => 'stdClass', 'next_run' => null],
                ['trigger' => 'every 1 minute', 'provider' => 'stdClass', 'next_run' => '2025-01-01T00:01:00.250000+00:00'],
            ]],
            ['name' => 'empty', 'messages' => []],
        ]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));

        $this->assertSame(0, $tester->execute(['schedule' => ['default'], '--format' => 'json', '--date' => '2025-01-01T00:00:00.250000+00:00']));
        $this->assertSame(['schedules' => [
            ['name' => 'default', 'messages' => [
                ['trigger' => 'every 1 minute', 'provider' => 'stdClass', 'next_run' => '2025-01-01T00:01:00.250000+00:00'],
            ]],
        ]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testJsonOutputWithoutSchedules()
    {
        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn([]);
        $tester = new CommandTester(new DebugCommand($schedules));

        $this->assertSame(2, $tester->execute(['--format' => 'json']));
        $this->assertSame(['schedules' => []], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testUnsupportedFormat()
    {
        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn([]);
        $tester = new CommandTester(new DebugCommand($schedules));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Supported formats are "txt" and "json".');

        $tester->execute(['--format' => 'xml']);
    }

    public function testExecuteWithoutSchedules()
    {
        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn([])
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute([], ['decorated' => false]);

        $display = preg_replace('/ +$/m', '', $tester->getDisplay(true));
        $this->assertSame("\nScheduler\n=========\n\n [ERROR] No schedules found.\n\n", $display);
    }

    public function testExecuteWithScheduleWithoutTriggerDoesNotDisplayMessage()
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::trigger(new CallbackTrigger(static fn () => null, 'test'), new \stdClass()));

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute([], ['decorated' => false]);

        $this->assertSame("\n".
            "Scheduler\n".
            "=========\n".
            "\n".
            "schedule_name\n".
            "-------------\n".
            "\n".
            " --------- ---------- ------------- ------------- \n".
            "  Trigger   Provider   Next Run On   Next Run In  \n".
            " --------- ---------- ------------- ------------- \n".
            "\n", $tester->getDisplay(true));
    }

    public function testExecuteWithScheduleWithoutTriggerShowingNoNextRunWithAllOption()
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::trigger(new CallbackTrigger(static fn () => null, 'test'), new \stdClass()));

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute(['--all' => true], ['decorated' => false]);

        $this->assertSame("\n".
            "Scheduler\n".
            "=========\n".
            "\n".
            "schedule_name\n".
            "-------------\n".
            "\n".
            " --------- ---------- ------------- ------------- \n".
            "  Trigger   Provider   Next Run On   Next Run In  \n".
            " --------- ---------- ------------- ------------- \n".
            "  test      stdClass   -             -            \n".
            " --------- ---------- ------------- ------------- \n".
            "\n", $tester->getDisplay(true));
    }

    public function testExecuteWithSchedule()
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every('first day of next month', new \stdClass()));

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute([], ['decorated' => false]);

        $this->assertMatchesRegularExpression("/\n".
            "Scheduler\n".
            "=========\n".
            "\n".
            "schedule_name\n".
            "-------------\n".
            "\n".
            " ------------------------------- ---------- --------------------------------- ------------- \n".
            "  Trigger                         Provider   Next Run On                       Next Run In  \n".
            " ------------------------------- ---------- --------------------------------- ------------- \n".
            "  every first day of next month   stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   [^\n]+  \n".
            ' ------------------------------- ---------- --------------------------------- ------------- '.
            "\n/", $tester->getDisplay(true));
    }

    #[DataProvider('provideSorting')]
    public function testExecuteWithScheduleAndSortOption(bool $sorted, string $expected)
    {
        $schedule = new Schedule();
        $schedule
            ->add(RecurringMessage::every('3 minutes', new \stdClass()))
            ->add(RecurringMessage::every('1 minute', new \stdClass()))
            ->add(RecurringMessage::every('2 minutes', new \stdClass()))
        ;

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute(['--sort' => $sorted], ['decorated' => false]);

        $this->assertMatchesRegularExpression($expected, $tester->getDisplay(true));
    }

    public static function provideSorting(): iterable
    {
        yield 'Not sorted results' => [
            false,
            "/\n".
            "Scheduler\n".
            "=========\n".
            "\n".
            "schedule_name\n".
            "-------------\n".
            "\n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "  Trigger           Provider   Next Run On                       Next Run In  \n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "  every 3 minutes   stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   3 min        \n".
            "  every 1 minute    stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   1 min        \n".
            "  every 2 minutes   stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   2 min        \n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "\n/",
        ];

        yield 'Sorted results' => [
            true,
            "/\n".
            "Scheduler\n".
            "=========\n".
            "\n".
            "schedule_name\n".
            "-------------\n".
            "\n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "  Trigger           Provider   Next Run On                       Next Run In  \n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "  every 1 minute    stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   1 min        \n".
            "  every 2 minutes   stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   2 min        \n".
            "  every 3 minutes   stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   3 min        \n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "\n/",
        ];
    }

    public function testExecuteWithSortAndAllListsNullNextRunFirst()
    {
        $schedule = new Schedule();
        $schedule
            ->add(RecurringMessage::every('2 minutes', new \stdClass()))
            ->add(RecurringMessage::trigger(new CallbackTrigger(static fn () => null, 'terminated'), new \stdClass()))
            ->add(RecurringMessage::every('1 minute', new \stdClass()))
        ;

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute(['--sort' => true, '--all' => true], ['decorated' => false]);

        $this->assertMatchesRegularExpression("/\n".
            "Scheduler\n".
            "=========\n".
            "\n".
            "schedule_name\n".
            "-------------\n".
            "\n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "  Trigger           Provider   Next Run On                       Next Run In  \n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "  terminated        stdClass   -                                 -            \n".
            "  every 1 minute    stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   1 min        \n".
            "  every 2 minutes   stdClass   \w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}   2 min        \n".
            " ----------------- ---------- --------------------------------- ------------- \n".
            "\n/", $tester->getDisplay(true));
    }

    public function testExecuteWithSortPreservesInsertionOrderOnTies()
    {
        $schedule = new Schedule();
        $schedule
            ->add(RecurringMessage::trigger(new CallbackTrigger(static fn (\DateTimeImmutable $run) => $run->modify('+1 minute'), 'first'), new \stdClass()))
            ->add(RecurringMessage::trigger(new CallbackTrigger(static fn (\DateTimeImmutable $run) => $run->modify('+1 minute'), 'second'), new \stdClass()))
            ->add(RecurringMessage::trigger(new CallbackTrigger(static fn (\DateTimeImmutable $run) => $run->modify('+1 minute'), 'third'), new \stdClass()))
        ;

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute(['--sort' => true], ['decorated' => false]);

        $display = $tester->getDisplay(true);
        $firstPos = strpos($display, 'first');
        $secondPos = strpos($display, 'second');
        $thirdPos = strpos($display, 'third');

        $this->assertNotFalse($firstPos);
        $this->assertNotFalse($secondPos);
        $this->assertNotFalse($thirdPos);
        $this->assertLessThan($secondPos, $firstPos);
        $this->assertLessThan($thirdPos, $secondPos);
    }

    public function testExecuteWithStatefulScheduleUsesStoredCheckpoint()
    {
        $cache = new ArrayAdapter();
        $checkpointTime = new \DateTimeImmutable('2024-01-15 10:00:00 UTC');
        $cache->get('scheduler_checkpoint_schedule_name', static fn (ItemInterface $item) => [$checkpointTime, 0, $checkpointTime]);

        $schedule = (new Schedule())->stateful($cache);
        $schedule->add(RecurringMessage::every('1 hour', new \stdClass()));

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute([], ['decorated' => false]);

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('stateful', $display);
        // "every 1 hour" seeded with checkpoint 2024-01-15 10:00:00 UTC ⇒ next run 11:00:00 UTC, not "now + 1h"
        $this->assertStringContainsString('Mon, 15 Jan 2024 11:00:00 +0000', $display);
        // the run is long overdue, so the remaining time is negative and measured from now, not from the checkpoint
        $this->assertMatchesRegularExpression('/Mon, 15 Jan 2024 11:00:00 \+0000\s+-\d+ y,/', $display);
    }

    #[DataProvider('providePreviewOptions')]
    public function testPreview(array $options, array $expected)
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every('90 minutes', new \stdClass()), RecurringMessage::every('1 hour', new \stdClass()));
        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['default' => $schedule]);
        $schedules->method('get')->willReturn($schedule);

        $tester = new CommandTester(new DebugCommand($schedules));
        $tester->execute(['--date' => '2026-08-15 12:00:00 UTC'] + $options);

        preg_match_all('/Sat, 15 Aug 2026 (\d\d:\d\d):00 \+0000\s+\d/', $tester->getDisplay(), $matches);
        $this->assertSame($expected, $matches[1]);
    }

    public static function providePreviewOptions(): iterable
    {
        yield 'one per task' => [['--next' => '1'], ['13:00', '13:30']];
        yield 'per task' => [['--next' => '2'], ['13:00', '13:30', '14:00', '15:00']];
        yield 'until inclusive' => [['--until' => '2026-08-15 14:00:00 UTC'], ['13:00', '13:30', '14:00']];
        yield 'limit each task' => [['--next' => '2', '--until' => '+150 minutes'], ['13:00', '13:30', '14:00']];
    }

    #[DataProvider('provideCutPreviews')]
    public function testPreviewTellsWhenTheListIsCut(array $options, int $runs, bool $cut)
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every(1, new \stdClass()));
        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['default' => $schedule]);
        $schedules->method('get')->willReturn($schedule);

        $tester = new CommandTester(new DebugCommand($schedules));
        $tester->execute(['--date' => '2026-08-15 12:00:00 UTC'] + $options);

        $this->assertSame($runs, substr_count($tester->getDisplay(), 'every 1 seconds'));
        $this->assertSame($cut, str_contains($tester->getDisplay(), '[WARNING] The list stops after 1000 runs per recurring message.'));
    }

    public static function provideCutPreviews(): iterable
    {
        yield 'until only' => [['--until' => '+1 hour'], 1000, true];
        yield 'until with few runs' => [['--until' => '+1 minute'], 60, false];
        yield 'explicit limit' => [['--until' => '+1 hour', '--next' => '1000'], 1000, false];
    }

    public function testInvalidPreviewCount()
    {
        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['default' => Schedule::class]);
        $tester = new CommandTester(new DebugCommand($schedules));

        $this->assertSame(2, $tester->execute(['--next' => '0']));
        $this->assertStringContainsString('positive integer', $tester->getDisplay());
    }

    public function testExecuteRendersTheTimeUntilTheNextRun()
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every('1 hour', new \stdClass()));

        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['schedule_name' => $schedule]);
        $schedules->method('get')->willReturn($schedule);

        $tester = new CommandTester(new DebugCommand($schedules));
        $tester->execute(['--date' => '2026-08-15 12:00:00 UTC'], ['decorated' => false]);

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Next Run In', $display);
        $this->assertMatchesRegularExpression('/Sat, 15 Aug 2026 13:00:00 \+0000\s+1 h\s/', $display);
    }

    public function testExecuteRendersSubSecondsAsFractionalSeconds()
    {
        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every('1 hour', new \stdClass(), from: new \DateTimeImmutable('2026-08-15 12:00:00 UTC')));

        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['schedule_name' => $schedule]);
        $schedules->method('get')->willReturn($schedule);

        $tester = new CommandTester(new DebugCommand($schedules));
        $tester->execute(['--date' => '2026-08-15 12:00:00.25 UTC'], ['decorated' => false]);

        $this->assertMatchesRegularExpression('/Sat, 15 Aug 2026 13:00:00 \+0000\s+59 min, 59.75 s\s/', $tester->getDisplay(true));
    }

    #[DataProvider('provideDatesResolvedWithTheClock')]
    #[Group('time-sensitive')]
    public function testExecuteResolvesTheDateWithTheClock(array $input, string $nextRun)
    {
        ClockMock::withClockMock((new \DateTimeImmutable('2030-01-01 06:00:00'))->getTimestamp());

        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every('1 hour', new \stdClass()));

        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['schedule_name' => $schedule]);
        $schedules->method('get')->willReturn($schedule);

        $tester = new CommandTester(new DebugCommand($schedules));
        $tester->execute($input, ['decorated' => false]);

        $this->assertMatchesRegularExpression('/'.preg_quote((new \DateTimeImmutable($nextRun))->format('r'), '/').'\s+1 h\s/', $tester->getDisplay(true));
    }

    public static function provideDatesResolvedWithTheClock(): iterable
    {
        yield 'now' => [[], '2030-01-01 07:00:00'];
        yield 'relative date' => [['--date' => '+1 day'], '2030-01-02 07:00:00'];
    }

    #[DataProvider('provideDatesResolvedWithTheClock')]
    public function testExecuteResolvesTheDateWithTheGivenClock(array $input, string $nextRun)
    {
        self::mockTime('2020-01-01 00:00:00');

        $schedule = new Schedule();
        $schedule->add(RecurringMessage::every('1 hour', new \stdClass()));

        $schedules = $this->createStub(ServiceProviderInterface::class);
        $schedules->method('getProvidedServices')->willReturn(['schedule_name' => $schedule]);
        $schedules->method('get')->willReturn($schedule);

        $tester = new CommandTester(new DebugCommand($schedules, new MockClock('2030-01-01 06:00:00', date_default_timezone_get())));
        $tester->execute($input, ['decorated' => false]);

        $this->assertMatchesRegularExpression('/'.preg_quote((new \DateTimeImmutable($nextRun))->format('r'), '/').'\s+1 h\s/', $tester->getDisplay(true));
    }

    public function testExecuteWithStatefulScheduleWithoutCheckpointFallsBackToNow()
    {
        // Stateful schedule but no checkpoint stored yet ⇒ command must not mention "stateful" and use "now".
        $cache = new ArrayAdapter();

        $schedule = (new Schedule())->stateful($cache);
        $schedule->add(RecurringMessage::every('1 hour', new \stdClass()));

        $schedules = $this->createMock(ServiceProviderInterface::class);
        $schedules
            ->expects($this->once())
            ->method('getProvidedServices')
            ->willReturn(['schedule_name' => $schedule])
        ;
        $schedules
            ->expects($this->once())
            ->method('get')
            ->willReturn($schedule)
        ;

        $command = new DebugCommand($schedules);
        $tester = new CommandTester($command);

        $tester->execute([], ['decorated' => false]);

        $display = $tester->getDisplay(true);
        $this->assertStringNotContainsString('stateful', $display);
        $this->assertMatchesRegularExpression('/every 1 hour\s+stdClass\s+\w{3}, \d{1,2} \w{3} \d{4} \d{2}:\d{2}:\d{2} (\+|-)\d{4}/', $display);
    }
}
