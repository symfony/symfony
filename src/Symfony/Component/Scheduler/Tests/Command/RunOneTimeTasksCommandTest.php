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
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Scheduler\Command\RunOneTimeTasksCommand;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;

class RunOneTimeTasksCommandTest extends TestCase
{
    private InMemoryStore $store;

    /**
     * @var string[]
     */
    private array $handled = [];

    private bool $fail = false;

    /**
     * @var string[]
     */
    private array $down = [];

    /**
     * @var string[]
     */
    private array $failingAfter = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryStore();
    }

    public function testThePendingTasksAreRun()
    {
        $tester = $this->createTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('2026-12-a: done', $display);
        $this->assertStringContainsString('2026-12-b: done', $display);
        $this->assertStringContainsString('[OK] Dispatched 2 one-time tasks.', $display);
        $this->assertSame(['first', 'second'], $this->handled);
    }

    public function testNothingIsRunWhenNoTaskIsPending()
    {
        $tester = $this->createTester();
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('[INFO] No pending one-time task.', $tester->getDisplay(true));
        $this->assertSame(['first', 'second'], $this->handled);
    }

    public function testAFailureIsReported()
    {
        $this->fail = true;
        $tester = $this->createTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['id' => ['2026-12-a']]));

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('2026-12-a: failed (RuntimeException: The index is not reachable.)', $display);
        $this->assertStringContainsString('[ERROR] 1 of 1 one-time task failed', $display);
        $this->assertSame(OneTimeTaskState::Failed, $this->store->get('2026-12-a')->state);
        $this->assertNull($this->store->get('2026-12-b'));
    }

    public function testATaskThatCannotBeDispatchedIsReportedAndStaysPending()
    {
        $this->down = ['first'];
        $tester = $this->createTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('2026-12-a: not dispatched (Symfony\Component\Messenger\Exception\TransportException: The transport is down.)', $display);
        $this->assertStringContainsString('2026-12-b: done', $display);
        $this->assertStringContainsString('[ERROR] 1 one-time task could not be dispatched and stays pending', $display);
        $this->assertNull($this->store->get('2026-12-a'));
        $this->assertSame(['second'], $this->handled);

        $this->down = [];

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('[OK] Dispatched 1 one-time task.', $tester->getDisplay(true));
        $this->assertSame(OneTimeTaskState::Done, $this->store->get('2026-12-a')->state);
        $this->assertSame(['second', 'first'], $this->handled);
    }

    public function testATaskThatRanBeforeSomethingElseFailedIsReportedAndIsDone()
    {
        $this->failingAfter = ['first'];
        $tester = $this->createTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('2026-12-a: done, then failed (RuntimeException: The mailer is down.)', $display);
        $this->assertStringContainsString('2026-12-b: done', $display);
        $this->assertStringContainsString('[ERROR] 1 one-time task ran before something else failed: it is not', $display);
        $this->assertStringNotContainsString('not dispatched (', $display);
        $this->assertSame(OneTimeTaskState::Done, $this->store->get('2026-12-a')->state);
        $this->assertSame(['first', 'second'], $this->handled);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('No pending one-time task.', $tester->getDisplay(true));
        $this->assertSame(['first', 'second'], $this->handled);
    }

    public function testAFailedTaskIsRunAgainWhenForced()
    {
        $this->fail = true;
        $tester = $this->createTester();
        $tester->execute(['id' => ['2026-12-a']]);
        $this->fail = false;

        $this->assertSame(Command::SUCCESS, $tester->execute(['id' => ['2026-12-a']]));
        $this->assertStringContainsString('No pending one-time task among the given ones', $tester->getDisplay(true));
        $this->assertSame([], $this->handled);

        $this->assertSame(Command::SUCCESS, $tester->execute(['id' => ['2026-12-a'], '--force' => true]));
        $this->assertStringContainsString('[OK] Dispatched 1 one-time task.', $tester->getDisplay(true));
        $this->assertSame(['first'], $this->handled);
        $this->assertSame(OneTimeTaskState::Done, $this->store->get('2026-12-a')->state);
    }

    public function testForcingRequiresTheIdsOfTheTasks()
    {
        $tester = $this->createTester();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "--force" option requires the ids of the tasks to run again.');

        $tester->execute(['--force' => true]);
    }

    public function testThePendingTasksAreSkipped()
    {
        $tester = $this->createTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--skip' => true]));
        $this->assertStringContainsString('[OK] Recorded 2 one-time tasks as skipped.', $tester->getDisplay(true));
        $this->assertSame(OneTimeTaskState::Skipped, $this->store->get('2026-12-a')->state);
        $this->assertSame(OneTimeTaskState::Skipped, $this->store->get('2026-12-b')->state);
        $this->assertSame([], $this->handled);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--skip' => true]));
        $this->assertStringContainsString('[INFO] No pending one-time task to skip.', $tester->getDisplay(true));
    }

    public function testSkippingAndForcingAreExclusive()
    {
        $tester = $this->createTester();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "--force" and "--skip" options cannot be used together.');

        $tester->execute(['id' => ['2026-12-a'], '--force' => true, '--skip' => true]);
    }

    public function testTheIdsAreCompleted()
    {
        $tester = new CommandCompletionTester($this->createCommand());

        $this->assertSame(['2026-12-a', '2026-12-b'], $tester->complete(['']));
    }

    private function createTester(): CommandTester
    {
        return new CommandTester($this->createCommand());
    }

    private function createCommand(): RunOneTimeTasksCommand
    {
        $bus = new MessageBus([
            new class($this->down) implements MiddlewareInterface {
                public function __construct(
                    private array &$down,
                ) {
                }

                public function handle(Envelope $envelope, StackInterface $stack): Envelope
                {
                    if (\in_array($envelope->getMessage()->getServiceId(), $this->down, true)) {
                        throw new TransportException('The transport is down.');
                    }

                    return $stack->next()->handle($envelope, $stack);
                }
            },
            new class($this->failingAfter) implements MiddlewareInterface {
                public function __construct(
                    private array &$failingAfter,
                ) {
                }

                public function handle(Envelope $envelope, StackInterface $stack): Envelope
                {
                    $envelope = $stack->next()->handle($envelope, $stack);

                    if (\in_array($envelope->getMessage()->getServiceId(), $this->failingAfter, true)) {
                        throw new DelayedMessageHandlingException([new \RuntimeException('The mailer is down.')], $envelope);
                    }

                    return $envelope;
                }
            },
            new HandleMessageMiddleware(new HandlersLocator([ServiceCallMessage::class => [function (ServiceCallMessage $message): void {
                if ($this->fail) {
                    throw new \RuntimeException('The index is not reachable.');
                }

                $this->handled[] = $message->getServiceId();
            }]])),
        ]);

        return new RunOneTimeTasksCommand(new OneTimeTaskRunner(['2026-12-b' => new ServiceCallMessage('second'), '2026-12-a' => new ServiceCallMessage('first')], $this->store, $bus));
    }
}
