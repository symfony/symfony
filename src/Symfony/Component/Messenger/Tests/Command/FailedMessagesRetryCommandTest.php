<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Command;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

class FailedMessagesRetryCommandTest extends TestCase
{
    #[BackupGlobals(true)]
    public function testBasicRunWithServiceLocator()
    {
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        $series = [
            [[10], new Envelope(new \stdClass())],
            [[12], new Envelope(new \stdClass())],
        ];

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->exactly(2))->method('find')
            ->willReturnCallback(function (...$args) use (&$series) {
                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        // message will eventually be ack'ed in Worker
        $receiver->expects($this->exactly(2))->method('ack');

        $dispatcher = new EventDispatcher();
        $bus = $this->createMock(MessageBusInterface::class);
        // the bus should be called in the worker
        $bus->expects($this->exactly(2))->method('dispatch')->willReturn(new Envelope(new \stdClass()));

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver]),
            $bus,
            $dispatcher
        );

        $tester = new CommandTester($command);
        $tester->execute(['id' => [10, 12], '--force' => true]);

        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new \stdClass()));
        $transport->send(new Envelope(new \stdClass()));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        (new Worker(['async' => $transport], new MessageBus(), $dispatcher))->run();

        $this->assertCount(2, $transport->getAcknowledged());
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
        $this->assertStringContainsString('To retry all the messages, run symfony console messenger:consume failure_receiver', $tester->getDisplay());
        $this->assertStringNotContainsString('Available failure transports are:', $tester->getDisplay());
    }

    public function testBasicRunWithServiceLocatorMultipleFailedTransportsDefined()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);
        $receiver->method('all')->willReturn([]);

        $dispatcher = new EventDispatcher();

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([
                $failureTransportName => static fn () => $receiver,
                'failure_receiver_2' => static fn () => $receiver,
                'failure_receiver_3' => static fn () => $receiver,
            ]),
            new MessageBus(),
            $dispatcher
        );
        $tester = new CommandTester($command);
        $tester->setInputs([0]);
        $tester->execute(['--force' => true]);

        $expectedLadingMessage = <<<EOF
            > Available failure transports are: failure_receiver, failure_receiver_2, failure_receiver_3
            EOF;
        $this->assertStringContainsString($expectedLadingMessage, $tester->getDisplay());
    }

    public function testBasicRunWithServiceLocatorWithSpecificFailureTransport()
    {
        $series = [
            [[10], new Envelope(new \stdClass())],
            [[12], new Envelope(new \stdClass())],
        ];

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->exactly(2))->method('find')
            ->willReturnCallback(function (...$args) use (&$series) {
                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        // message will eventually be ack'ed in Worker
        $receiver->expects($this->exactly(2))->method('ack');

        $dispatcher = new EventDispatcher();
        $bus = $this->createMock(MessageBusInterface::class);
        // the bus should be called in the worker
        $bus->expects($this->exactly(2))->method('dispatch')->willReturn(new Envelope(new \stdClass()));

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver]),
            $bus,
            $dispatcher
        );

        $tester = new CommandTester($command);
        $tester->execute(['id' => [10, 12], '--transport' => $failureTransportName, '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testCompletingTransport()
    {
        $globalFailureReceiverName = 'failure_receiver';

        $receiver = $this->createStub(ListableReceiverInterface::class);

        $command = new FailedMessagesRetryCommand(
            $globalFailureReceiverName,
            new ServiceLocator([
                'global_receiver' => static fn () => $receiver,
                $globalFailureReceiverName => static fn () => $receiver,
            ]),
            new MessageBus(),
            new EventDispatcher()
        );
        $tester = new CommandCompletionTester($command);

        $suggestions = $tester->complete(['--transport']);
        $this->assertSame(['global_receiver', 'failure_receiver'], $suggestions);
    }

    public function testCompleteId()
    {
        $globalFailureReceiverName = 'failure_receiver';

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(50)->willReturn([
            Envelope::wrap(new \stdClass(), [new TransportMessageIdStamp('2ab50dfa1fbf')]),
            Envelope::wrap(new \stdClass(), [new TransportMessageIdStamp('78c2da843723')]),
        ]);

        $command = new FailedMessagesRetryCommand(
            $globalFailureReceiverName,
            new ServiceLocator([$globalFailureReceiverName => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );
        $tester = new CommandCompletionTester($command);

        $suggestions = $tester->complete(['']);

        $this->assertSame(['2ab50dfa1fbf', '78c2da843723'], $suggestions);
    }

    public function testCompleteIdWithSpecifiedTransport()
    {
        $globalFailureReceiverName = 'failure_receiver';
        $anotherFailureReceiverName = 'another_receiver';

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(50)->willReturn([
            Envelope::wrap(new \stdClass(), [new TransportMessageIdStamp('2ab50dfa1fbf')]),
            Envelope::wrap(new \stdClass(), [new TransportMessageIdStamp('78c2da843723')]),
        ]);

        $command = new FailedMessagesRetryCommand(
            $globalFailureReceiverName,
            new ServiceLocator([$anotherFailureReceiverName => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );
        $tester = new CommandCompletionTester($command);

        $suggestions = $tester->complete(['--transport', $anotherFailureReceiverName, ' ']);

        $this->assertSame(['2ab50dfa1fbf', '78c2da843723'], $suggestions);
    }

    public function testSuccessMessageGoesToStdout()
    {
        $envelope = new Envelope(new \stdClass(), [new TransportMessageIdStamp('some_id')]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with('some_id')->willReturn($envelope);

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);
        $tester->setInputs(['retry']);
        $tester->execute(['id' => ['some_id']], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('All done!', $stdout);
        $this->assertStringNotContainsString('All done!', $stderr);
    }

    public function testCommentsGoToStderr()
    {
        $envelope = new Envelope(new \stdClass(), [new TransportMessageIdStamp('some_id')]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with('some_id')->willReturn($envelope);

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);
        $tester->setInputs(['retry']);
        $tester->execute(['id' => ['some_id']], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('Quit this command with CONTROL-C', $stderr);
        $this->assertStringNotContainsString('Quit this command with CONTROL-C', $stdout);
    }

    public function testPendingMessageCountGoesToStdout()
    {
        $receiver = new class implements ListableReceiverInterface, MessageCountAwareInterface {
            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }

            public function find(mixed $id): ?Envelope
            {
                return null;
            }

            public function all(?int $limit = null): iterable
            {
                return [];
            }

            public function getMessageCount(): int
            {
                return 5;
            }
        };

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);
        $tester->execute(['--force' => true], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('There are', $stdout);
        $this->assertStringContainsString('5', $stdout);
        $this->assertStringContainsString('messages pending', $stdout);
        $this->assertStringNotContainsString('messages pending', $stderr);
    }

    public function testSkipRunWithServiceLocator()
    {
        $failureTransportName = 'failure_receiver';
        $originalTransportName = 'original_receiver';

        $receiver = $this->createMock(ListableReceiverInterface::class);

        $dispatcher = new EventDispatcher();

        $receiver->expects($this->once())->method('find')
            ->willReturn(Envelope::wrap(new \stdClass(), [
                new SentToFailureTransportStamp($originalTransportName),
            ]));

        $receiver->expects($this->never())->method('ack');
        $receiver->expects($this->never())->method('reject');

        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver]),
            new MessageBus(),
            $dispatcher
        );

        $tester = new CommandTester($command);
        $tester->setInputs(['skip']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot requeue the skipped message');
        $tester->execute(['id' => ['10']]);
    }

    public function testSkipKeepsTheOriginalWhenNoSenderCanRequeueIt()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturn(new Envelope(new \stdClass(), [new SentToFailureTransportStamp('removed')]));
        $receiver->expects($this->never())->method('reject');
        $receiver->expects($this->never())->method('ack');

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator([])));
        $command = new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver]), new MessageBus(), $dispatcher);
        $tester = new CommandTester($command);
        $tester->setInputs(['skip']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot requeue the skipped message');
        $tester->execute(['id' => ['10']]);
    }

    public function testRedispatchRunWithServiceLocator()
    {
        $message = new \stdClass();
        $redeliveryStamp = new RedeliveryStamp(2);
        $envelope = new Envelope($message, [
            new ReceivedStamp('async'),
            new ConsumedByWorkerStamp(),
            new SentToFailureTransportStamp('async'),
            new TransportMessageIdStamp('failed-id'),
            $redeliveryStamp,
        ]);

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with('failed-id')->willReturn($envelope);
        $receiver->expects($this->once())->method('ack')->with($envelope);
        $receiver->expects($this->never())->method('reject');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')
            ->with($this->callback(function (Envelope $dispatchedEnvelope) use ($message, $redeliveryStamp) {
                $this->assertSame($message, $dispatchedEnvelope->getMessage());
                $this->assertNull($dispatchedEnvelope->last(ReceivedStamp::class));
                $this->assertNull($dispatchedEnvelope->last(ConsumedByWorkerStamp::class));
                $this->assertNull($dispatchedEnvelope->last(SentToFailureTransportStamp::class));
                $this->assertNull($dispatchedEnvelope->last(TransportMessageIdStamp::class));
                $this->assertSame($redeliveryStamp, $dispatchedEnvelope->last(RedeliveryStamp::class));

                return true;
            }))
            ->willReturnCallback(static fn (Envelope $dispatchedEnvelope) => $dispatchedEnvelope);

        $failureTransportName = 'failure_receiver';
        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver]),
            $bus,
            new EventDispatcher(),
        );

        $tester = new CommandTester($command);
        $tester->execute(['id' => ['failed-id'], '--force' => true, '--redispatch' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    #[TestWith([null])]
    #[TestWith([['failure_receiver']])]
    public function testRedispatchDecodesADecodingFailureWithTheSerializerOfItsOriginalTransport(?array $failureTransportNames)
    {
        $serializer = new PhpSerializer();
        $envelope = MessageDecodingFailedException::wrap($serializer->encode(new Envelope(new DummyMessage('a'))), 'Could not decode.')
            ->with(new SentToFailureTransportStamp('async'), new TransportMessageIdStamp('failed-id'));

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturn($envelope);
        $receiver->expects($this->once())->method('ack');
        $receiver->expects($this->never())->method('reject');

        $async = new InMemoryTransport();
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware(new ServiceLocator(['async' => static fn () => $serializer]), $failureTransportNames),
            new FailedMessageProcessingMiddleware($failureTransportNames),
            new SendMessageMiddleware(new SendersLocator([DummyMessage::class => ['async']], new ServiceLocator(['async' => static fn () => $async]))),
        ]);

        $command = new FailedMessagesRetryCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]), $bus, new EventDispatcher());

        $tester = new CommandTester($command);
        $tester->execute(['id' => ['failed-id'], '--force' => true, '--redispatch' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
        $this->assertCount(1, $sent = $async->getSent());
        $this->assertEquals(new DummyMessage('a'), $sent[0]->getMessage());
        $this->assertSame([], $sent[0]->all(SentToFailureTransportStamp::class));
    }

    public function testRedispatchDecodesADecodingFailureOnARestrictedBus()
    {
        $serializer = new PhpSerializer();
        $envelope = MessageDecodingFailedException::wrap($serializer->encode(new Envelope(new DummyMessage('a'))), 'Could not decode.')
            ->with(new SentToFailureTransportStamp('async'), new TransportMessageIdStamp('failed-id'));

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturn($envelope);
        $receiver->expects($this->once())->method('ack');
        $receiver->expects($this->never())->method('reject');

        $async = new InMemoryTransport();
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware(new ServiceLocator(['async' => static fn () => $serializer]), ['failure_receiver']),
            new FailedMessageProcessingMiddleware(['failure_receiver']),
            new SendMessageMiddleware(new SendersLocator([DummyMessage::class => ['async']], new ServiceLocator(['async' => static fn () => $async]))),
        ], [DummyMessageInterface::class]);

        $command = new FailedMessagesRetryCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]), $bus, new EventDispatcher());

        $tester = new CommandTester($command);
        $tester->execute(['id' => ['failed-id'], '--force' => true, '--redispatch' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
        $this->assertCount(1, $sent = $async->getSent());
        $this->assertEquals(new DummyMessage('a'), $sent[0]->getMessage());
    }

    #[TestWith([null])]
    #[TestWith([['failure_receiver']])]
    public function testRetryRunsTheHandlersOfTheOriginalTransportOfADecodingFailure(?array $failureTransportNames)
    {
        $serializer = new PhpSerializer();
        $envelope = MessageDecodingFailedException::wrap($serializer->encode(new Envelope(new DummyMessage('a'))), 'Could not decode.')
            ->with(new SentToFailureTransportStamp('async'), new TransportMessageIdStamp('failed-id'));

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturn($envelope);
        $receiver->expects($this->once())->method('ack');
        $receiver->expects($this->never())->method('reject');

        $handled = [];
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware(new ServiceLocator(['async' => static fn () => $serializer]), $failureTransportNames),
            new FailedMessageProcessingMiddleware($failureTransportNames),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [
                new HandlerDescriptor(static function (DummyMessage $message) use (&$handled) { $handled[] = $message->getMessage(); }, ['from_transport' => 'async']),
            ]])),
        ]);

        $command = new FailedMessagesRetryCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]), $bus, new EventDispatcher());

        $tester = new CommandTester($command);
        $tester->execute(['id' => ['failed-id'], '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
        $this->assertSame(['a'], $handled);
    }

    public function testRedispatchRateAppliesAcrossWorkersAndIncludesFailedAttempts()
    {
        $clock = new MockClock('2026-01-01 12:00:00 UTC');
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturnCallback(static fn ($id) => new Envelope(new \stdClass(), [new TransportMessageIdStamp($id)]));
        $receiver->expects($this->exactly(2))->method('ack');
        $receiver->expects($this->never())->method('reject');

        $times = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use ($clock, &$times) {
            $times[] = $clock->now()->format('s.v');
            if (1 === \count($times)) {
                $clock->sleep(0.1);
                throw new \RuntimeException('Transport is down');
            }
            if (2 === \count($times)) {
                $clock->sleep(0.8);
            }

            return $envelope;
        });

        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver]), $bus, new EventDispatcher(), null, null, null, $clock));
        $tester->execute(['id' => ['a', 'b', 'c'], '--force' => true, '--redispatch' => true, '--max-rate' => '2']);

        $this->assertSame(['00.000', '00.500', '01.300'], $times);
        $this->assertSame('01.300', $clock->now()->format('s.v'));
    }

    #[TestWith([['--max-rate' => '1'], 'The "--max-rate" option requires "--redispatch".'])]
    #[TestWith([['--redispatch' => true, '--max-rate' => '0'], 'The "--max-rate" option must be a positive integer.'])]
    #[TestWith([['--redispatch' => true, '--max-rate' => '1.5'], 'The "--max-rate" option must be a positive integer.'])]
    public function testInvalidMaxRate(array $options, string $message)
    {
        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator([]), new MessageBus(), new EventDispatcher()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        $tester->execute($options);
    }

    public function testRedispatchRateSurvivesInterruptedSleep()
    {
        $clock = new MockClock('2026-01-01 12:00:00 UTC');
        $interruptedClock = $this->createStub(SymfonyClockInterface::class);
        $interruptedClock->method('now')->willReturnCallback($clock->now(...));
        $interruptedClock->method('sleep')->willReturnCallback(static fn ($seconds) => $clock->sleep(min($seconds, 0.3)));
        $tester = $this->createCommandTester([
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(1)]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(2)]),
        ], [1, 2], $interruptedClock);

        $tester->execute(['--redispatch' => true, '--force' => true, '--max-rate' => '2', '--max' => '2']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame('00.500', $clock->now()->format('s.v'));
    }

    public function testMaxRateWithLimitedSelection()
    {
        $clock = new MockClock('2026-01-01 12:00:00 UTC');
        $tester = $this->createCommandTester([
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(1)]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(2)]),
        ], [1, 2], $clock);
        $tester->execute(['--redispatch' => true, '--force' => true, '--max-rate' => '100', '--max' => '10000']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame('00.010', $clock->now()->format('s.v'));
    }

    public function testRedispatchKeepsTheMessageWhenTheBusThrows()
    {
        $envelope = new Envelope(new \stdClass(), [
            new SentToFailureTransportStamp('async'),
            new TransportMessageIdStamp('failed-id'),
        ]);

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->exactly(2))->method('find')->willReturn($envelope);
        $receiver->expects($this->never())->method('ack');
        $receiver->expects($this->never())->method('reject');

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('Transport is down'));

        $failureTransportName = 'failure_receiver';
        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver]),
            $bus,
            new EventDispatcher(),
        );

        $tester = new CommandTester($command);
        $tester->execute(['id' => ['failed-id', 'other-id'], '--force' => true, '--redispatch' => true]);

        // every id is still attempted, and the run does not report success
        $this->assertStringContainsString('Transport is down', $tester->getDisplay());
        $this->assertStringNotContainsString('[OK] All done!', $tester->getDisplay());
    }

    public function testMaxAppliesAfterFiltering()
    {
        $tester = $this->createCommandTester([
            new Envelope(new \Exception(), [new TransportMessageIdStamp(10)]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(20)]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(30)]),
        ], [20]);

        $tester->execute(['--class-filter' => 'stdClass', '--max' => '1', '--force' => true]);
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testMaxWithoutFiltersLimitsTheReceiver()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(2)->willReturn([]);
        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver]), new MessageBus(), new EventDispatcher()));

        $tester->execute(['--max' => '2', '--force' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[OK] No failed messages were found.', $tester->getDisplay());
    }

    public function testMaxRequiresAListableReceiver()
    {
        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => fn () => $this->createStub(ReceiverInterface::class)]), new MessageBus(), new EventDispatcher()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "failed" receiver does not support the "--max" option.');
        $tester->execute(['--max' => '2', '--force' => true]);
    }

    public function testMaxCannotBeCombinedWithIds()
    {
        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator([]), new MessageBus(), new EventDispatcher()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('You cannot specify message ids when using the "--max" option.');
        $tester->execute(['id' => [10], '--max' => '2', '--force' => true]);
    }

    public function testInvalidMax()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);
        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver]), new MessageBus(), new EventDispatcher()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "--max" option must be a positive integer.');
        $tester->execute(['--max' => '0', '--force' => true]);
    }

    public function testRetryMessagesFilteredByClass()
    {
        $anotherClass = new class extends \stdClass {};

        $envelopes = [
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(10)]),
            new Envelope(new $anotherClass(), [new TransportMessageIdStamp(20)]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(30)]),
        ];

        $tester = $this->createCommandTester($envelopes, [10, 30]);
        $tester->execute(['--class-filter' => 'stdClass', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryMessagesFilteredByReceiver()
    {
        $tester = $this->createCommandTester([
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(10), new SentToFailureTransportStamp('orders')]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(20), new SentToFailureTransportStamp('billing')]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(30)]),
        ], [10]);
        $tester->execute(['--receiver-filter' => 'orders', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryMessagesFilteredByException()
    {
        $tester = $this->createCommandTester([
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(10), ErrorDetailsStamp::create(new \RuntimeException())]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(20), ErrorDetailsStamp::create(new \LogicException())]),
        ], [10]);
        $tester->execute(['--exception-filter' => \RuntimeException::class, '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryMessagesFilteredByFailureTime()
    {
        $envelopes = [
            $this->createFailedEnvelope(10, '2024-05-01 10:00:00'),
            $this->createFailedEnvelope(20, '2024-05-02 10:00:00'),
            $this->createFailedEnvelope(30, '2024-05-03 10:00:00'),
        ];

        $tester = $this->createCommandTester($envelopes, [20]);
        $tester->execute(['--failed-after' => '2024-05-02 00:00:00', '--failed-before' => '2024-05-02 23:59:59', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryMessagesFilteredByRelativeFailureTime()
    {
        $envelopes = [
            $this->createFailedEnvelope(10, '-1 year'),
            $this->createFailedEnvelope(20, '-1 minute'),
        ];

        $tester = $this->createCommandTester($envelopes, [20]);
        $tester->execute(['--failed-after' => '-1 hour', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryMessagesFilteredByRelativeFailureTimeFollowsTheClock()
    {
        $envelopes = [
            $this->createFailedEnvelope(10, '2024-05-02 10:00:00 UTC'),
            $this->createFailedEnvelope(20, '2024-05-02 11:30:00 UTC'),
        ];

        $tester = $this->createCommandTester($envelopes, [20], new MockClock('2024-05-02 12:00:00 UTC'));
        $tester->execute(['--failed-after' => '-1 hour', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryMessagesFilteredByClassAndFailureTime()
    {
        $anotherClass = new class extends \stdClass {};

        $envelopes = [
            $this->createFailedEnvelope(10, '2024-05-02 10:00:00'),
            new Envelope(new $anotherClass(), [new TransportMessageIdStamp(20), new RedeliveryStamp(0, new \DateTimeImmutable('2024-05-02 11:00:00'))]),
            $this->createFailedEnvelope(30, '2024-05-05 10:00:00'),
        ];

        $tester = $this->createCommandTester($envelopes, [10]);
        $tester->execute(['--class-filter' => 'stdClass', '--failed-before' => '2024-05-03 00:00:00', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryExcludesMessagesWithoutRedeliveryStampWhenFilteringByFailureTime()
    {
        $envelopes = [
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(10)]),
            $this->createFailedEnvelope(20, '2024-05-02 10:00:00'),
        ];

        $tester = $this->createCommandTester($envelopes, [20]);
        $tester->execute(['--failed-after' => '2024-05-01 00:00:00', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryIncludesMessagesWithoutRedeliveryStampWhenFilteringByClassOnly()
    {
        $envelopes = [
            new Envelope(new \stdClass(), [new TransportMessageIdStamp(10)]),
            $this->createFailedEnvelope(20, '2024-05-02 10:00:00'),
        ];

        $tester = $this->createCommandTester($envelopes, [10, 20]);
        $tester->execute(['--class-filter' => 'stdClass', '--force' => true]);

        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testRetryWithIdsAndFilterThrows()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('You cannot specify message ids when using the "--class-filter", "--exception-filter", "--receiver-filter", "--failed-after" or "--failed-before" options.');
        $tester->execute(['id' => [10], '--class-filter' => 'stdClass']);
    }

    public function testRetryWithFilterMatchingNothingThrows()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn([
            $this->createFailedEnvelope(10, '2024-05-02 10:00:00'),
        ]);

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No failed messages were found with this filter.');
        $tester->execute(['--failed-after' => '2024-06-01 00:00:00', '--force' => true]);
    }

    public function testRetryWithFilterOnNonListableReceiverThrows()
    {
        $receiver = $this->createStub(ReceiverInterface::class);

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "failure_receiver" receiver does not support filtering messages.');
        $tester->execute(['--class-filter' => 'stdClass', '--force' => true]);
    }

    public function testRetryWithUnparsableFailureTimeThrows()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            new MessageBus(),
            new EventDispatcher()
        );

        $tester = new CommandTester($command);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value of the "--failed-after" option is not a valid date: "not a date".');
        $tester->execute(['--failed-after' => 'not a date']);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testHandleSignalWithoutRunningWorker()
    {
        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator([]),
            $this->createStub(MessageBusInterface::class),
            new EventDispatcher(),
        );

        $this->assertFalse($command->handleSignal(\SIGTERM));
    }

    #[RequiresPhpExtension('pcntl')]
    public function testFirstSignalStopsRetryingTheRemainingMessages()
    {
        $exitCodes = [];
        $tester = $this->createSignalableCommandTester(static function (FailedMessagesRetryCommand $command) use (&$exitCodes) {
            $exitCodes[] = $command->handleSignal(\SIGTERM);
        });

        $tester->execute(['id' => ['failed-id', 'other-id'], '--force' => true]);

        $this->assertSame([false], $exitCodes);
        $this->assertStringNotContainsString('[OK] All done!', $tester->getDisplay());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testSecondSignalForcesTheQuit()
    {
        $exitCodes = [];
        $tester = $this->createSignalableCommandTester(static function (FailedMessagesRetryCommand $command) use (&$exitCodes) {
            $exitCodes[] = $command->handleSignal(\SIGTERM);
            $exitCodes[] = $command->handleSignal(\SIGINT);
            $exitCodes[] = $command->handleSignal(\SIGINT, 3);
            $exitCodes[] = $command->handleSignal(\SIGINT, false);
        });

        $tester->execute(['id' => ['failed-id'], '--force' => true]);

        $this->assertSame([false, 128 + \SIGINT, 3, false], $exitCodes);
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testSecondCtrlCForcesTheQuitOnWindows()
    {
        $exitCodes = [];
        $tester = $this->createSignalableCommandTester(static function (FailedMessagesRetryCommand $command) use (&$exitCodes) {
            $exitCodes[] = $command->getSubscribedSignals();
            $exitCodes[] = $command->handleSignal(2);
            $exitCodes[] = $command->handleSignal(2);
            $exitCodes[] = $command->handleSignal(2, 3);
            $exitCodes[] = $command->handleSignal(2, false);
        });

        $tester->execute(['id' => ['failed-id'], '--force' => true]);

        $this->assertSame([[2], false, 130, 3, false], $exitCodes);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testOnlySigintReceivedWhileStoppingForcesTheQuit()
    {
        $exitCodes = [];
        $tester = $this->createSignalableCommandTester(static function (FailedMessagesRetryCommand $command) use (&$exitCodes) {
            $exitCodes[] = $command->handleSignal(\SIGALRM);
            $exitCodes[] = $command->handleSignal(\SIGINT);
            $exitCodes[] = $command->handleSignal(\SIGTERM);
            $exitCodes[] = $command->handleSignal(\SIGQUIT);
            $exitCodes[] = $command->handleSignal(\SIGALRM);
            $exitCodes[] = $command->handleSignal(\SIGINT);
        });

        $tester->execute(['id' => ['failed-id'], '--force' => true]);

        $this->assertSame([false, false, false, false, false, 128 + \SIGINT], $exitCodes);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testSignalStaysGracefulWhenTheWorkerWasStoppedWithoutASignal()
    {
        $exitCodes = [];
        $tester = $this->createSignalableCommandTester(static function (FailedMessagesRetryCommand $command, Worker $worker) use (&$exitCodes) {
            $worker->stop();
            $exitCodes[] = $command->handleSignal(\SIGINT);
        });

        $tester->execute(['id' => ['failed-id'], '--force' => true]);

        $this->assertSame([false], $exitCodes);
        $this->assertStringNotContainsString('[OK] All done!', $tester->getDisplay());
    }

    public function testSkipRequeuesMessageWithoutOriginalTransportInFailureTransport()
    {
        $failureTransportName = 'failure_receiver';

        $message = new \stdClass();

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->willReturn(new Envelope($message));
        $receiver->expects($this->never())->method('ack');
        $receiver->expects($this->once())->method('reject');

        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')
            ->with($this->callback(static fn (Envelope $envelope) => $message === $envelope->getMessage()))
            ->willReturnArgument(0);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator([$failureTransportName => static fn () => $sender])));

        $command = new FailedMessagesRetryCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver]),
            new MessageBus(),
            $dispatcher
        );

        $tester = new CommandTester($command);
        $tester->setInputs(['skip']);

        $tester->execute(['id' => ['10']]);
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testSkipDoesNotTrustAMessageThatWasNotVerified()
    {
        $this->assertFalse(TrustStamp::isEnvelopeTrusted($this->skip(new Envelope(new \stdClass()))));
        $this->assertFalse(TrustStamp::isEnvelopeTrusted($this->skip(new Envelope(new \stdClass(), [TrustStamp::untrusted()]))));
    }

    public function testSkipKeepsAVerifiedMessageTrusted()
    {
        $this->assertTrue(TrustStamp::isEnvelopeTrusted($this->skip(new Envelope(new \stdClass(), [TrustStamp::trusted()]))));
    }

    public function testSkipRequeuesMessageWhoseOriginalTransportDoesNotExistAnymore()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->willReturn(new Envelope(new \stdClass(), [new SentToFailureTransportStamp('old_name')]));
        $receiver->expects($this->once())->method('reject');

        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')
            ->with($this->callback(static fn (Envelope $envelope) => 'old_name' === $envelope->last(SentToFailureTransportStamp::class)->getOriginalReceiverName()))
            ->willReturnArgument(0);
        $otherSender = $this->createMock(SenderInterface::class);
        $otherSender->expects($this->never())->method('send');

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator([
            'other' => static fn () => $otherSender,
            'new_name' => static fn () => $sender,
        ]), null, ['other' => 'other_failed', 'new_name' => 'failed']));

        $command = new FailedMessagesRetryCommand(
            'failed',
            new ServiceLocator(['failed' => static fn () => $receiver]),
            new MessageBus(),
            $dispatcher
        );

        $tester = new CommandTester($command);
        $tester->setInputs(['skip']);

        $tester->execute(['id' => ['10']]);
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testInteractiveRunAsksOnlyOnceForSkippedMessages()
    {
        $transport = new class implements ListableReceiverInterface, SenderInterface {
            public array $envelopes = [];
            private int $lastId = 0;

            public function send(Envelope $envelope): Envelope
            {
                $id = ++$this->lastId;

                return $this->envelopes[$id] = $envelope->with(new TransportMessageIdStamp($id));
            }

            public function all(?int $limit = null): iterable
            {
                yield from \array_slice($this->envelopes, 0, $limit);
            }

            public function find(mixed $id): ?Envelope
            {
                return $this->envelopes[$id] ?? null;
            }

            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
                $this->reject($envelope);
            }

            public function reject(Envelope $envelope): void
            {
                unset($this->envelopes[$envelope->last(TransportMessageIdStamp::class)->getId()]);
            }
        };

        foreach (['first', 'second', 'third'] as $message) {
            $transport->send(new Envelope(new DummyMessage($message), [new SentToFailureTransportStamp('async')]));
        }

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['async' => static fn () => $transport])));

        $command = new FailedMessagesRetryCommand(
            'failed',
            new ServiceLocator(['failed' => static fn () => $transport]),
            new MessageBus(),
            $dispatcher
        );

        $tester = new CommandTester($command);

        for ($i = 0; $i < 2; ++$i) {
            $tester->setInputs(['skip', 'delete', 'skip', 'delete']);
            $tester->execute([]);

            $this->assertSame(3 - $i, substr_count($tester->getDisplay(), 'Please select an action'));
        }

        $this->assertSame(['first'], \array_map(static fn ($envelope) => $envelope->getMessage()->getMessage(), array_values($transport->envelopes)));
    }

    #[RequiresPhpExtension('pcntl')]
    public function testRunStopsWhenSignalWasReceivedBeforeTheWorkerWasCreated()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturn(new Envelope(new \stdClass()));
        $receiver->expects($this->never())->method('ack');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        $command = new FailedMessagesRetryCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]), $bus, new EventDispatcher());

        $this->assertFalse($command->handleSignal(\SIGTERM));

        $tester = new CommandTester($command);
        $tester->execute(['id' => [10, 12], '--force' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringNotContainsString('[OK]', $tester->getDisplay());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testRunIgnoresKeepaliveSignalReceivedBeforeTheWorkerWasCreated()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->method('find')->willReturn(new Envelope(new \stdClass()));
        $receiver->expects($this->once())->method('ack');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willReturn(new Envelope(new \stdClass()));

        $command = new FailedMessagesRetryCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]), $bus, new EventDispatcher());

        $this->assertFalse($command->handleSignal(\SIGALRM));

        $tester = new CommandTester($command);
        $tester->execute(['id' => [10], '--force' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    private function createFailedEnvelope(int $id, string $failedAt): Envelope
    {
        return new Envelope(new \stdClass(), [
            new TransportMessageIdStamp($id),
            new RedeliveryStamp(0, new \DateTimeImmutable($failedAt)),
        ]);
    }

    /**
     * @param Envelope[] $envelopes   the messages listed by the failure transport
     * @param int[]      $expectedIds the ids expected to be retried, in order
     */
    private function createCommandTester(array $envelopes, array $expectedIds, ClockInterface $clock = new Clock()): CommandTester
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn($envelopes);
        $receiver->expects($this->exactly(\count($expectedIds)))->method('find')
            ->willReturnCallback(function (...$args) use ($envelopes, &$expectedIds) {
                $this->assertSame([array_shift($expectedIds)], $args);

                foreach ($envelopes as $envelope) {
                    if ([$envelope->last(TransportMessageIdStamp::class)->getId()] === $args) {
                        return $envelope;
                    }
                }

                return null;
            })
        ;
        $receiver->expects($this->exactly(\count($expectedIds)))->method('ack');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(\count($expectedIds)))->method('dispatch')->willReturn(new Envelope(new \stdClass()));

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            $bus,
            new EventDispatcher(),
            null,
            null,
            null,
            $clock,
        );

        return new CommandTester($command);
    }

    /**
     * Returns the envelope that the failure transport holds once the given one, as received from it, is skipped.
     */
    private function skip(Envelope $envelope): Envelope
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->willReturn($envelope);

        $failureTransport = new InMemoryTransport();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['failure_receiver' => static fn () => $failureTransport])));

        $command = new FailedMessagesRetryCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]), new MessageBus(), $dispatcher);

        $tester = new CommandTester($command);
        $tester->setInputs(['skip']);
        $tester->execute(['id' => ['10']]);

        $tester->assertCommandIsSuccessful();
        $this->assertCount(1, $skipped = $failureTransport->get());

        return $skipped[0];
    }

    private function createSignalableCommandTester(callable $onMessage): CommandTester
    {
        $command = null;

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->willReturn(new Envelope(new \stdClass(), [
            new SentToFailureTransportStamp('async'),
            new TransportMessageIdStamp('failed-id'),
        ]));

        $worker = null;

        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$command, &$worker, $onMessage) {
            $onMessage($command, $worker);

            return $envelope;
        });

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(WorkerStartedEvent::class, static function (WorkerStartedEvent $event) use (&$worker) {
            $worker = $event->getWorker();
        });

        $command = new FailedMessagesRetryCommand(
            'failure_receiver',
            new ServiceLocator(['failure_receiver' => static fn () => $receiver]),
            $bus,
            $eventDispatcher,
        );

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($application->get('messenger:failed:retry'));
    }
}
