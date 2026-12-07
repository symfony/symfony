<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\OneTimeTask;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskStamp;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;

class OneTimeTaskRunnerTest extends TestCase
{
    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new InMemoryTransport();
    }

    public function testPendingTasksAreDispatchedInTheOrderOfTheirIds()
    {
        $store = new InMemoryStore();
        $clock = new MockClock('2026-12-06 03:12:44');
        $second = new ServiceCallMessage('second');
        $first = new ServiceCallMessage('first');
        $runner = new OneTimeTaskRunner(['2026-12-b' => $second, '2026-12-a' => $first], $store, $this->createAsyncBus(), $clock);

        $records = $runner->run();

        $this->assertSame(['2026-12-a', '2026-12-b'], array_keys($records));
        $this->assertSame(OneTimeTaskState::Dispatched, $records['2026-12-a']->state);
        $this->assertSame(OneTimeTaskState::Dispatched, $records['2026-12-b']->state);
        $this->assertSame($clock->now()->getTimestamp(), $records['2026-12-a']->createdAt->getTimestamp());

        $sent = $this->transport->getSent();
        $this->assertCount(2, $sent);
        $this->assertSame($first, $sent[0]->getMessage());
        $this->assertSame('2026-12-a', $sent[0]->last(OneTimeTaskStamp::class)->id);
        $this->assertSame($second, $sent[1]->getMessage());
        $this->assertSame('2026-12-b', $sent[1]->last(OneTimeTaskStamp::class)->id);
    }

    public function testATaskIsDispatchedOnlyOnce()
    {
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], new InMemoryStore(), $this->createAsyncBus());

        $this->assertCount(1, $runner->run());
        $this->assertSame([], $runner->run());
        $this->assertCount(1, $this->transport->getSent());
    }

    public function testATaskClaimedByAnotherProcessIsNotDispatched()
    {
        $store = new InMemoryStore();
        $store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable());
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], $store, $this->createAsyncBus());

        $this->assertSame([], $runner->run());
        $this->assertSame([], $this->transport->getSent());
    }

    public function testATaskHandledBeforeTheBusReturnsIsDone()
    {
        $handled = [];
        $store = new InMemoryStore();
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], $store, $this->createSyncBus(static function (ServiceCallMessage $message) use (&$handled): void {
            $handled[] = $message->getServiceId();
        }));

        $records = $runner->run();

        $this->assertSame(['first'], $handled);
        $this->assertSame(OneTimeTaskState::Done, $records['2026-12-a']->state);
        $this->assertSame(OneTimeTaskState::Done, $store->get('2026-12-a')->state);
    }

    public function testATaskThatFailsIsRecordedAsFailedAndTheOtherTasksStillRun()
    {
        $store = new InMemoryStore();
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first'), '2026-12-b' => new ServiceCallMessage('second')], $store, $this->createSyncBus(static function (ServiceCallMessage $message): void {
            if ('first' === $message->getServiceId()) {
                throw new \RuntimeException('The index is not reachable.');
            }
        }));

        $records = $runner->run();

        $this->assertSame(OneTimeTaskState::Failed, $records['2026-12-a']->state);
        $this->assertSame('RuntimeException: The index is not reachable.', $records['2026-12-a']->error);
        $this->assertSame(OneTimeTaskState::Done, $records['2026-12-b']->state);
        $this->assertNull($records['2026-12-b']->error);
    }

    public function testATaskWhoseMessageCannotBeSentStaysPendingAndTheOtherTasksStillRun()
    {
        $store = new InMemoryStore();
        $down = ['first'];
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first'), '2026-12-b' => new ServiceCallMessage('second')], $store, $this->createAsyncBus($down));

        $records = $runner->run([], false, $errors);

        $this->assertSame(['2026-12-b'], array_keys($records));
        $this->assertSame(['2026-12-a'], array_keys($errors));
        $this->assertInstanceOf(TransportException::class, $errors['2026-12-a']);
        $this->assertSame('The transport is down.', $errors['2026-12-a']->getMessage());
        $this->assertNull($store->get('2026-12-a'));
        $this->assertSame(OneTimeTaskState::Dispatched, $store->get('2026-12-b')->state);
        $this->assertCount(1, $this->transport->getSent());

        $down = [];
        $records = $runner->run([], false, $errors);

        $this->assertSame(['2026-12-a'], array_keys($records));
        $this->assertSame([], $errors);
        $this->assertSame(OneTimeTaskState::Dispatched, $store->get('2026-12-a')->state);
        $this->assertCount(2, $this->transport->getSent());
        $this->assertSame('2026-12-a', $this->transport->getSent()[1]->last(OneTimeTaskStamp::class)->id);
    }

    public function testATaskIsDoneWhenAMessageItDispatchedToBeHandledAfterItFails()
    {
        $handled = 0;
        $store = new InMemoryStore();
        $bus = new MessageBus([
            new DispatchAfterCurrentBusMiddleware(),
            new HandleMessageMiddleware(new HandlersLocator([
                ServiceCallMessage::class => [static function () use (&$bus, &$handled): void {
                    ++$handled;
                    $bus->dispatch(new \stdClass(), [new DispatchAfterCurrentBusStamp()]);
                }],
                \stdClass::class => [static fn () => throw new \RuntimeException('The mailer is down.')],
            ])),
        ]);
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first'), '2026-12-b' => new ServiceCallMessage('second')], $store, $bus);

        $records = $runner->run([], false, $errors);

        $this->assertSame(['2026-12-a', '2026-12-b'], array_keys($records));
        $this->assertSame(OneTimeTaskState::Done, $records['2026-12-a']->state);
        $this->assertNull($records['2026-12-a']->error);
        $this->assertSame(OneTimeTaskState::Done, $store->get('2026-12-b')->state);
        $this->assertSame(['2026-12-a', '2026-12-b'], array_keys($errors));
        $this->assertInstanceOf(DelayedMessageHandlingException::class, $errors['2026-12-a']);
        $this->assertSame('RuntimeException: The mailer is down.', OneTimeTaskRunner::describeError($errors['2026-12-a']));

        $this->assertSame([], $runner->run([], false, $errors));
        $this->assertSame([], $errors);
        $this->assertSame(2, $handled);
    }

    public function testAForcedTaskWhoseMessageCannotBeSentKeepsItsRecord()
    {
        $store = new InMemoryStore();
        $failedAt = new \DateTimeImmutable('2026-12-06 03:12:44');
        $store->create('2026-12-a', OneTimeTaskState::Dispatched, $failedAt);
        $store->transition('2026-12-a', OneTimeTaskState::Failed, $failedAt, [], 'RuntimeException: The index is not reachable.');
        $down = ['first'];
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], $store, $this->createAsyncBus($down), new MockClock('2026-12-07 10:00:00'));

        $this->assertSame([], $runner->run(['2026-12-a'], true, $errors));
        $this->assertSame(['2026-12-a'], array_keys($errors));

        $record = $store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Failed, $record->state);
        $this->assertSame('RuntimeException: The index is not reachable.', $record->error);
        $this->assertSame($failedAt->getTimestamp(), $record->updatedAt->getTimestamp());
    }

    public function testAFailedTaskOnlyRunsAgainWhenForced()
    {
        $fail = true;
        $store = new InMemoryStore();
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], $store, $this->createSyncBus(static function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('The index is not reachable.');
            }
        }));

        $runner->run();
        $fail = false;

        $this->assertSame([], $runner->run());
        $this->assertSame([], $runner->run(['2026-12-a']));
        $this->assertSame(OneTimeTaskState::Failed, $store->get('2026-12-a')->state);

        $records = $runner->run(['2026-12-a'], true);

        $this->assertSame(OneTimeTaskState::Done, $records['2026-12-a']->state);
        $this->assertNull($records['2026-12-a']->error);
    }

    public function testForcingRequiresTheIdsOfTheTasks()
    {
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], new InMemoryStore(), $this->createAsyncBus());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tasks can only be forced to run again one by one: pass their ids.');

        $runner->run([], true);
    }

    public function testOnlyTheGivenTasksAreConsidered()
    {
        $store = new InMemoryStore();
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first'), '2026-12-b' => new ServiceCallMessage('second')], $store, $this->createAsyncBus());

        $this->assertSame(['2026-12-b'], array_keys($runner->run(['2026-12-b'])));
        $this->assertNull($store->get('2026-12-a'));
    }

    public function testAnUnknownTaskIsRejected()
    {
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first')], new InMemoryStore(), $this->createAsyncBus());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown one-time task "2026-12-z": the declared tasks are "2026-12-a".');

        $runner->run(['2026-12-z']);
    }

    public function testSkippingRecordsThePendingTasksWithoutDispatchingThem()
    {
        $store = new InMemoryStore();
        $store->create('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());
        $runner = new OneTimeTaskRunner(['2026-12-a' => new ServiceCallMessage('first'), '2026-12-b' => new ServiceCallMessage('second')], $store, $this->createAsyncBus());

        $records = $runner->skip();

        $this->assertSame(['2026-12-b'], array_keys($records));
        $this->assertSame(OneTimeTaskState::Skipped, $store->get('2026-12-b')->state);
        $this->assertSame(OneTimeTaskState::Done, $store->get('2026-12-a')->state);
        $this->assertSame([], $this->transport->getSent());
        $this->assertSame([], $runner->run());
    }

    public function testTheStampsOfAnEnvelopeAreKept()
    {
        $message = new ServiceCallMessage('first');
        $runner = new OneTimeTaskRunner(['2026-12-a' => new Envelope($message, [new DelayStamp(5000)])], new InMemoryStore(), $this->createAsyncBus());

        $runner->run();

        $sent = $this->transport->getSent();
        $this->assertSame($message, $sent[0]->getMessage());
        $this->assertSame(5000, $sent[0]->last(DelayStamp::class)->getDelay());
        $this->assertSame('2026-12-a', $sent[0]->last(OneTimeTaskStamp::class)->id);
    }

    public function testNumericIdsAreRecordedAsStrings()
    {
        $store = new InMemoryStore();
        $runner = new OneTimeTaskRunner(['20261206' => new ServiceCallMessage('first')], $store, $this->createAsyncBus());

        $runner->run(['20261206']);

        $this->assertSame(OneTimeTaskState::Dispatched, $store->get('20261206')->state);
        $this->assertSame('20261206', $this->transport->getSent()[0]->last(OneTimeTaskStamp::class)->id);
    }

    /**
     * @param string[] $down The service ids of the messages that cannot be sent
     */
    private function createAsyncBus(array &$down = []): MessageBusInterface
    {
        $sender = new class($this->transport, $down) implements SenderInterface {
            public function __construct(
                private readonly InMemoryTransport $transport,
                private array &$down,
            ) {
            }

            public function send(Envelope $envelope): Envelope
            {
                if (\in_array($envelope->getMessage()->getServiceId(), $this->down, true)) {
                    throw new TransportException('The transport is down.');
                }

                return $this->transport->send($envelope);
            }
        };

        return new MessageBus([
            new SendMessageMiddleware(new SendersLocator([ServiceCallMessage::class => ['async']], new ServiceLocator(['async' => static fn () => $sender]))),
            new HandleMessageMiddleware(new HandlersLocator([])),
        ]);
    }

    private function createSyncBus(callable $handler): MessageBusInterface
    {
        return new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([ServiceCallMessage::class => [$handler]])),
        ]);
    }
}
