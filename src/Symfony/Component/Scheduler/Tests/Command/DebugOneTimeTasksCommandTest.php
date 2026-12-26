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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Scheduler\Command\DebugOneTimeTasksCommand;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;

class DebugOneTimeTasksCommandTest extends TestCase
{
    public function testNoTask()
    {
        $store = new InMemoryStore();
        $tester = new CommandTester(new DebugOneTimeTasksCommand(new OneTimeTaskRunner([], $store, new MessageBus()), $store));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('[INFO] No one-time task is declared.', $tester->getDisplay(true));
    }

    public function testTheTasksAreListedWithTheirState()
    {
        $doneAt = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $store = new InMemoryStore();
        $store->create('2026-11-reindex', OneTimeTaskState::Done, $doneAt);
        $store->create('2026-12-backfill', OneTimeTaskState::Dispatched, $doneAt);
        $store->transition('2026-12-backfill', OneTimeTaskState::Failed, $doneAt, [], 'RuntimeException: The index is not reachable.');
        $store->create('2026-12-translate', OneTimeTaskState::Done, $doneAt);

        $runner = new OneTimeTaskRunner([
            '2026-12-translate' => new Envelope(new RunCommandMessage('app:translate --all'), [new TransportNamesStamp('async')]),
            '2026-12-backfill' => new ServiceCallMessage('App\Backfill', 'titles'),
            '2026-12-cleanup' => new ServiceCallMessage('App\Cleanup'),
        ], $store, new MessageBus());
        $tester = new CommandTester(new DebugOneTimeTasksCommand($runner, $store));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay(true);
        $since = preg_quote($doneAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'), '/');

        $this->assertMatchesRegularExpression('/Id\s+Task\s+State\s+Since/', $display);
        $this->assertMatchesRegularExpression('/2026-11-reindex\s+no longer declared\s+done\s+'.$since.'/', $display);
        $this->assertMatchesRegularExpression('/2026-12-backfill\s+@App\\\\Backfill::titles\s+failed\s+'.$since.'/', $display);
        $this->assertMatchesRegularExpression('/2026-12-cleanup\s+@App\\\\Cleanup\s+pending\s+-/', $display);
        $this->assertMatchesRegularExpression('/2026-12-translate\s+app:translate --all\s+done\s+'.$since.'/', $display);
        $this->assertStringContainsString('2026-12-backfill: RuntimeException: The index is not reachable.', $display);

        $this->assertLessThan(strpos($display, '2026-12-backfill'), strpos($display, '2026-11-reindex'));
        $this->assertLessThan(strpos($display, '2026-12-cleanup'), strpos($display, '2026-12-backfill'));
        $this->assertLessThan(strpos($display, '2026-12-translate'), strpos($display, '2026-12-cleanup'));
    }
}
