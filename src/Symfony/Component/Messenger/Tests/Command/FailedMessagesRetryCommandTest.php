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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Worker;

class FailedMessagesRetryCommandTest extends TestCase
{
    public function testBasicRunWithServiceLocator()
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
        $tester->execute(['id' => [10, 12], '--force' => true]);

        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new \stdClass()));
        $transport->send(new Envelope(new \stdClass()));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        (new Worker(['async' => $transport], new MessageBus(), $dispatcher))->run();

        $this->assertCount(2, $transport->getAcknowledged());
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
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
}
