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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\SerializedMessageStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

#[Group('time-sensitive')]
class FailedMessagesShowCommandTest extends TestCase
{
    private string|false $colSize;

    protected function setUp(): void
    {
        $this->colSize = getenv('COLUMNS');
        putenv('COLUMNS='.(119 + \strlen(\PHP_EOL)));
    }

    protected function tearDown(): void
    {
        putenv($this->colSize ? 'COLUMNS='.$this->colSize : 'COLUMNS');
    }

    #[BackupGlobals(true)]
    public function testBasicRunWithServiceLocator()
    {
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $redeliveryStamp = new RedeliveryStamp(0);
        $errorStamp = ErrorDetailsStamp::create(new \Exception('Things are bad!', 123));
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            $redeliveryStamp,
            $errorStamp,
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with(15)->willReturn($envelope);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );

        $tester = new CommandTester($command);
        $tester->execute(['id' => 15]);

        $this->assertStringContainsString(\sprintf(<<<EOF
            ------------- --------------------- 
              Class         stdClass             
              Message Id    15                   
              Failed at     %s  
              Error         Things are bad!      
              Error Code    123                  
              Error Class   Exception            
              Transport     async
            EOF,
            $redeliveryStamp->getRedeliveredAt()->format('Y-m-d H:i:s')),
            $tester->getDisplay(true));
        $this->assertStringContainsString('symfony console messenger:failed:retry 15 --transport=failure_receiver', $tester->getDisplay());
        $this->assertStringContainsString('symfony console messenger:failed:remove 15 --transport=failure_receiver', $tester->getDisplay());
    }

    public function testMultipleRedeliveryFailsWithServiceLocator()
    {
        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $redeliveryStamp1 = new RedeliveryStamp(0);
        $errorStamp = ErrorDetailsStamp::create(new \Exception('Things are bad!', 123));
        $redeliveryStamp2 = new RedeliveryStamp(0);
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            $redeliveryStamp1,
            $errorStamp,
            $redeliveryStamp2,
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with(15)->willReturn($envelope);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );
        $tester = new CommandTester($command);
        $tester->execute(['id' => 15]);
        $this->assertStringContainsString(\sprintf(<<<EOF
             ------------- --------------------- 
              Class         stdClass             
              Message Id    15                   
              Failed at     %s  
              Error         Things are bad!      
              Error Code    123                  
              Error Class   Exception            
              Transport     async
            EOF,
            $redeliveryStamp2->getRedeliveredAt()->format('Y-m-d H:i:s')),
            $tester->getDisplay(true));
    }

    public function testReceiverShouldBeListableWithServiceLocator()
    {
        $receiver = $this->createStub(ReceiverInterface::class);
        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );

        $this->expectExceptionMessage('The "failure_receiver" receiver does not support listing or showing specific messages.');

        $tester = new CommandTester($command);
        $tester->execute(['id' => 15]);
    }

    #[BackupGlobals(true)]
    public function testListMessagesWithServiceLocator()
    {
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $redeliveryStamp = new RedeliveryStamp(0);
        $errorStamp = ErrorDetailsStamp::create(new \RuntimeException('Things are bad!'));
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            $redeliveryStamp,
            $errorStamp,
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with()->willReturn([$envelope]);

        $failureTransportName = 'failure_receiver';
        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([
                $failureTransportName => static fn () => $receiver,
                'failure_receiver_2' => static fn () => $receiver,
                'failure_receiver_3' => static fn () => $receiver,
            ])
        );
        $tester = new CommandTester($command);
        $tester->setInputs([0]);
        $tester->execute([]);

        $this->assertStringContainsString(\sprintf(<<<EOF
            15   stdClass   %s   Things are bad!
            EOF,
            $redeliveryStamp->getRedeliveredAt()->format('Y-m-d H:i:s')),
            $tester->getDisplay(true));

        $expectedLoadingMessage = <<<EOF
            > Available failure transports are: failure_receiver, failure_receiver_2, failure_receiver_3
            EOF;

        $this->assertStringContainsString($expectedLoadingMessage, $tester->getDisplay());
        $this->assertStringContainsString('Run symfony console messenger:failed:show {id} --transport=failure_receiver -vv to see message details.', $tester->getDisplay());
    }

    public function testListMessagesReturnsNoMessagesFoundWithServiceLocator()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with()->willReturn([]);
        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );

        $tester = new CommandTester($command);
        $tester->execute([]);
        $this->assertStringContainsString('[OK] No failed messages were found.', $tester->getDisplay(true));
    }

    public function testListMessagesReturnsPaginatedMessagesWithServiceLocator()
    {
        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with()->willReturn([$envelope]);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );

        $tester = new CommandTester($command);
        $tester->execute(['--max' => 1]);
        $this->assertStringContainsString('Showing first 1 messages.', $tester->getDisplay(true));
    }

    public function testReceiverFilterUsesLastReceiverBeforeApplyingLimit()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);
        $receiver->method('all')->willReturn([
            new Envelope(new \stdClass(), [new TransportMessageIdStamp('first-id'), new SentToFailureTransportStamp('orders'), new SentToFailureTransportStamp('billing')]),
            new Envelope(new \stdClass(), [new TransportMessageIdStamp('second-id'), new SentToFailureTransportStamp('orders')]),
        ]);
        $tester = new CommandTester(new FailedMessagesShowCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver])));
        $tester->execute(['--receiver-filter' => 'orders', '--max' => 1]);

        $this->assertStringContainsString('second-id', $tester->getDisplay());
        $this->assertStringNotContainsString('first-id', $tester->getDisplay());
    }

    public function testExceptionFilterUsesLastErrorBeforeApplyingLimit()
    {
        $message = new Envelope(new \stdClass(), [new SentToFailureTransportStamp('async'), new RedeliveryStamp(0)]);
        $first = ErrorDetailsStamp::create(new \RuntimeException('Retry later'));
        $last = ErrorDetailsStamp::create(new \LogicException('Permanent failure'));
        $receiver = $this->createStub(ListableReceiverInterface::class);
        $receiver->method('all')->willReturn([
            $message->with(new TransportMessageIdStamp(1)),
            $message->with(new TransportMessageIdStamp(2), $first, $last),
            $message->with(new TransportMessageIdStamp(3), $first),
        ]);
        $tester = new CommandTester(new FailedMessagesShowCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver])));
        $tester->execute(['--exception-filter' => \RuntimeException::class, '--max' => 1]);

        $this->assertStringContainsString('Displaying only messages that failed with \'RuntimeException\'', $tester->getDisplay());
        $this->assertStringContainsString('Retry later', $tester->getDisplay());
        $this->assertStringNotContainsString('Permanent failure', $tester->getDisplay());
    }

    public function testListMessagesReturnsFilteredByClassMessage()
    {
        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->exactly(3))->method('all')->with()->willReturn([$envelope]);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator([$failureTransportName => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute([]);
        $this->assertStringContainsString('Things are bad!', $tester->getDisplay(true));
        $tester->execute(['--class-filter' => 'stdClass']);
        $this->assertStringContainsString('Things are bad!', $tester->getDisplay(true));
        $this->assertStringContainsString('Showing 1 message(s).', $tester->getDisplay(true));
        $this->assertStringContainsString('Displaying only \'stdClass\' messages', $tester->getDisplay(true));

        $tester->execute(['--class-filter' => 'namespace\otherClass']);
        $this->assertStringContainsString('[OK] No failed messages were found.', $tester->getDisplay(true));
        $this->assertStringContainsString('Displaying only \'namespace\otherClass\' messages', $tester->getDisplay(true));
    }

    public function testListMessagesAppliesMaxAfterClassFilter()
    {
        $transport = new InMemoryTransport();
        foreach ([\stdClass::class, \ArrayObject::class, \stdClass::class, \stdClass::class] as $i => $class) {
            $transport->send(new Envelope(new $class(), [ErrorDetailsStamp::create(new \RuntimeException('Error '.($i + 1)))]));
        }

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $transport]));

        $tester = new CommandTester($command);
        $tester->execute(['--class-filter' => 'stdClass', '--max' => 2]);

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Error 1', $display);
        $this->assertStringContainsString('Error 3', $display);
        $this->assertStringNotContainsString('Error 4', $display);
        $this->assertStringContainsString('Showing first 2 messages.', $display);
    }

    public function testListMessagesReturnsCountByClassName()
    {
        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with()->willReturn([$envelope, $envelope]);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator([$failureTransportName => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--stats' => 1]);
        $this->assertStringContainsString('stdClass   2', $tester->getDisplay(true));
    }

    public function testStatsGroupByLastException()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(3)->willReturn([
            new Envelope(new \stdClass(), [ErrorDetailsStamp::create(new \LogicException()), ErrorDetailsStamp::create(new \RuntimeException('first'))]),
            new Envelope(new \ArrayObject(), [ErrorDetailsStamp::create(new \RuntimeException('second'))]),
            new Envelope(new \stdClass()),
        ]);
        $tester = new CommandTester(new FailedMessagesShowCommand('failed', new ServiceLocator(['failed' => static fn () => $receiver])));
        $tester->execute(['--stats' => true, '--group-by' => 'exception', '--max' => 3]);

        $this->assertMatchesRegularExpression('/RuntimeException\s+2/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/\(unknown\)\s+1/', $tester->getDisplay());
        $this->assertStringNotContainsString('LogicException', $tester->getDisplay());
    }

    public function testGroupingRequiresStats()
    {
        $tester = new CommandTester(new FailedMessagesShowCommand('failed', new ServiceLocator([])));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "--group-by" option requires "--stats".');
        $tester->execute(['--group-by' => 'exception']);
    }

    public function testInvalidStatsGrouping()
    {
        $tester = new CommandTester(new FailedMessagesShowCommand('failed', new ServiceLocator([])));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "--group-by" option must be "class" or "exception".');
        $tester->execute(['--stats' => true, '--group-by' => 'invalid']);
    }

    public function testCompleteStatsGrouping()
    {
        $tester = new CommandCompletionTester(new FailedMessagesShowCommand('failed', new ServiceLocator([])));

        $this->assertSame(['class', 'exception'], $tester->complete(['--stats', '--group-by', '']));
    }

    public function testStatsIgnoresDefaultMaxAndCountsAllMessages()
    {
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(null)->willReturn([$envelope, $envelope, $envelope]);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand($failureTransportName, new ServiceLocator([$failureTransportName => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--stats' => true]);
        $this->assertStringContainsString('stdClass   3', $tester->getDisplay(true));
    }

    public function testStatsHonorsExplicitMax()
    {
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(10)->willReturn([$envelope]);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand($failureTransportName, new ServiceLocator([$failureTransportName => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--stats' => true, '--max' => 10]);
        $this->assertStringContainsString('stdClass   1', $tester->getDisplay(true));
    }

    public function testInvalidMessagesThrowsExceptionWithServiceLocator()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand(
            $failureTransportName,
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );

        $this->expectExceptionMessage('The message "15" was not found.');

        $tester = new CommandTester($command);
        $tester->execute(['id' => 15]);
    }

    public function testVeryVerboseOutputForSingleMessageContainsExceptionWithTraceWithServiceLocator()
    {
        $exception = new \RuntimeException('Things are bad!');
        $exceptionLine = __LINE__ - 1;
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create($exception),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with(42)->willReturn($envelope);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand($failureTransportName, new ServiceLocator([$failureTransportName => static fn () => $receiver]));
        $tester = new CommandTester($command);
        $tester->execute(['id' => 42], ['verbosity' => OutputInterface::VERBOSITY_VERY_VERBOSE]);
        $this->assertStringMatchesFormat(\sprintf(<<<'EOF'
            %%A
            Exception:
            ==========

            RuntimeException {
              message: "Things are bad!"
              code: 0
              file: "%s"
              line: %%d
              trace: {
            %%A
            EOF,
            __FILE__, $exceptionLine),
            $tester->getDisplay(true));
    }

    public function testVeryVerboseOutputForSingleMessageContainsStamps()
    {
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(2, new \DateTimeImmutable('2026-01-02 03:04:05 UTC')),
            new BusNameStamp('messenger.bus.default'),
            new HandledStamp('result', 'App\Handler\OrderHandler::__invoke'),
            new ReceivedStamp('failure_receiver'),
            new SerializedMessageStamp('{"serialized": "body"}'),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with(42)->willReturn($envelope);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand($failureTransportName, new ServiceLocator([$failureTransportName => static fn () => $receiver]));
        $tester = new CommandTester($command);
        $tester->execute(['id' => 42], ['verbosity' => OutputInterface::VERBOSITY_VERY_VERBOSE]);
        $this->assertStringMatchesFormat(<<<'EOF'
            %A
            Stamps:
            =======

            [
              Symfony\Component\Messenger\Stamp\TransportMessageIdStamp {
                -id: 15
              },
              Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp {
                -originalReceiverName: "async"
              },
              Symfony\Component\Messenger\Stamp\RedeliveryStamp {
                -redeliveredAt: DateTimeImmutable @1767323045 {%A}
                -retryCount: 2
              },
              Symfony\Component\Messenger\Stamp\BusNameStamp {
                -busName: "messenger.bus.default"
              },
              Symfony\Component\Messenger\Stamp\HandledStamp {
                -result: "result"
                -handlerName: "App\Handler\OrderHandler::__invoke"
              }
            ]

            Exception:
            ==========
            %A
            EOF,
            $tester->getDisplay(true));
    }

    public function testVeryVerboseOutputForSingleMessageWithoutStampsToDisplay()
    {
        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('failure_receiver'),
            ErrorDetailsStamp::create(new \RuntimeException('Things are bad!')),
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('find')->with(42)->willReturn($envelope);

        $failureTransportName = 'failure_receiver';

        $command = new FailedMessagesShowCommand($failureTransportName, new ServiceLocator([$failureTransportName => static fn () => $receiver]));
        $tester = new CommandTester($command);
        $tester->execute(['id' => 42], ['verbosity' => OutputInterface::VERBOSITY_VERY_VERBOSE]);
        $this->assertStringMatchesFormat(<<<'EOF'
            %A
            Stamps:
            =======

            (no data)

            Exception:
            ==========
            %A
            EOF,
            $tester->getDisplay(true));
    }

    public function testListMessagesWithServiceLocatorFromSpecificTransport()
    {
        $sentToFailureStamp = new SentToFailureTransportStamp('async');
        $redeliveryStamp = new RedeliveryStamp(0);
        $errorStamp = ErrorDetailsStamp::create(new \RuntimeException('Things are bad!'));
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp(15),
            $sentToFailureStamp,
            $redeliveryStamp,
            $errorStamp,
        ]);
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with()->willReturn([$envelope]);

        $failureTransportName = 'failure_receiver_another';

        $command = new FailedMessagesShowCommand(
            'global_but_not_used',
            new ServiceLocator([$failureTransportName => static fn () => $receiver])
        );

        $tester = new CommandTester($command);
        $tester->execute(['--transport' => $failureTransportName]);
        $this->assertStringContainsString(\sprintf(<<<EOF
            15   stdClass   %s   Things are bad!
            EOF,
            $redeliveryStamp->getRedeliveredAt()->format('Y-m-d H:i:s')),
            $tester->getDisplay(true));
    }

    public function testCompletingTransport()
    {
        $globalFailureReceiverName = 'failure_receiver';

        $receiver = $this->createStub(ListableReceiverInterface::class);

        $command = new FailedMessagesShowCommand(
            $globalFailureReceiverName,
            new ServiceLocator([
                'global_receiver' => $receiver,
                $globalFailureReceiverName => static fn () => $receiver,
            ])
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

        $command = new FailedMessagesShowCommand(
            $globalFailureReceiverName,
            new ServiceLocator([$globalFailureReceiverName => static fn () => $receiver])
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

        $command = new FailedMessagesShowCommand(
            $globalFailureReceiverName,
            new ServiceLocator([$anotherFailureReceiverName => static fn () => $receiver])
        );
        $tester = new CommandCompletionTester($command);

        $suggestions = $tester->complete(['--transport', $anotherFailureReceiverName, ' ']);

        $this->assertSame(['2ab50dfa1fbf', '78c2da843723'], $suggestions);
    }

    public function testTableOutputGoesToStdout()
    {
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp('2ab50dfa1fbf'),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
        ]);

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->with(50)->willReturn([$envelope]);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));
        $tester = new CommandTester($command);
        $tester->execute([], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('2ab50dfa1fbf', $stdout);
        $this->assertStringContainsString('messenger:failed:show', $stderr);
        $this->assertStringNotContainsString('2ab50dfa1fbf', $stderr);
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
                return 3;
            }
        };

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));
        $tester = new CommandTester($command);
        $tester->execute(['--max' => 5], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('There are', $stdout);
        $this->assertStringContainsString('3', $stdout);
        $this->assertStringContainsString('messages pending', $stdout);
        $this->assertStringNotContainsString('messages pending', $stderr);
    }

    public function testListMessagesFilteredByFailureTime()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn([
            $this->createFailedEnvelope(10, '2024-05-01 10:00:00', 'Older failure'),
            $this->createFailedEnvelope(20, '2024-05-02 10:00:00', 'Recent failure'),
            $this->createFailedEnvelope(30, '2024-05-03 10:00:00', 'Newest failure'),
        ]);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--failed-after' => '2024-05-02 00:00:00', '--failed-before' => '2024-05-02 23:59:59']);

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Recent failure', $display);
        $this->assertStringNotContainsString('Older failure', $display);
        $this->assertStringNotContainsString('Newest failure', $display);
        $this->assertStringContainsString('Displaying only messages that failed after 2024-05-02 00:00:00', $display);
        $this->assertStringContainsString('Displaying only messages that failed before 2024-05-02 23:59:59', $display);
        $this->assertStringContainsString('Showing 1 message(s).', $display);
    }

    public function testListMessagesFilteredByRelativeFailureTimeWithoutAClock()
    {
        ClockMock::withClockMock((new \DateTimeImmutable('2024-05-02 12:00:00 UTC'))->getTimestamp());

        $receiver = $this->createStub(ListableReceiverInterface::class);
        $receiver->method('all')->willReturn([
            $this->createFailedEnvelope(10, '2024-05-02 10:00:00 UTC', 'Older failure'),
            $this->createFailedEnvelope(20, '2024-05-02 11:30:00 UTC', 'Recent failure'),
        ]);

        $tester = new CommandTester(new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver])));
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $tester->execute(['--failed-after' => '-1 hour']);
        } finally {
            date_default_timezone_set($timezone);
        }

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Displaying only messages that failed after 2024-05-02 13:00:00', $display);
        $this->assertStringContainsString('Recent failure', $display);
        $this->assertStringNotContainsString('Older failure', $display);
    }

    public function testListMessagesFilteredByClassAndFailureTime()
    {
        $anotherClass = new class extends \stdClass {};

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn([
            $this->createFailedEnvelope(10, '2024-05-02 10:00:00', 'Matching failure'),
            new Envelope(new $anotherClass(), [
                new TransportMessageIdStamp(20),
                new RedeliveryStamp(0, new \DateTimeImmutable('2024-05-02 11:00:00')),
                ErrorDetailsStamp::create(new \RuntimeException('Other class failure')),
            ]),
            $this->createFailedEnvelope(30, '2024-05-05 10:00:00', 'Out of window failure'),
        ]);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--class-filter' => 'stdClass', '--failed-before' => '2024-05-03 00:00:00']);

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Matching failure', $display);
        $this->assertStringNotContainsString('Other class failure', $display);
        $this->assertStringNotContainsString('Out of window failure', $display);
    }

    public function testListMessagesExcludesMessagesWithoutRedeliveryStampWhenFilteringByFailureTime()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->exactly(2))->method('all')->willReturn([
            new Envelope(new \stdClass(), [
                new TransportMessageIdStamp(10),
                ErrorDetailsStamp::create(new \RuntimeException('Never redelivered')),
            ]),
            $this->createFailedEnvelope(20, '2024-05-02 10:00:00', 'Redelivered once'),
        ]);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute([]);

        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('Never redelivered', $display);
        $this->assertStringContainsString('Redelivered once', $display);

        $tester->execute(['--failed-after' => '2024-05-01 00:00:00']);

        $display = $tester->getDisplay(true);
        $this->assertStringNotContainsString('Never redelivered', $display);
        $this->assertStringContainsString('Redelivered once', $display);
    }

    public function testListMessagesPerClassFilteredByFailureTime()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn([
            $this->createFailedEnvelope(10, '2024-05-01 10:00:00', 'Older failure'),
            $this->createFailedEnvelope(20, '2024-05-02 10:00:00', 'Recent failure'),
            $this->createFailedEnvelope(30, '2024-05-03 10:00:00', 'Newest failure'),
        ]);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--stats' => true, '--failed-after' => '2024-05-02 00:00:00']);

        $this->assertStringContainsString('stdClass   2', $tester->getDisplay(true));
    }

    public function testListMessagesWithFilterMatchingNothing()
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn([
            $this->createFailedEnvelope(10, '2024-05-01 10:00:00', 'Older failure'),
        ]);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--failed-after' => '2024-06-01 00:00:00']);

        $this->assertStringContainsString('[OK] No failed messages were found.', $tester->getDisplay(true));
    }

    public function testShowWithIdAndFilterThrows()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('You cannot specify message ids when using the "--class-filter", "--exception-filter", "--receiver-filter", "--failed-after" or "--failed-before" options.');
        $tester->execute(['id' => '10', '--failed-after' => '2024-05-01 00:00:00']);
    }

    public function testShowWithUnparsableFailureTimeThrows()
    {
        $receiver = $this->createStub(ListableReceiverInterface::class);

        $command = new FailedMessagesShowCommand('failure_receiver', new ServiceLocator(['failure_receiver' => static fn () => $receiver]));

        $tester = new CommandTester($command);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value of the "--failed-after" option is not a valid date: "last thursdayish".');
        $tester->execute(['--failed-after' => 'last thursdayish']);
    }

    #[BackupGlobals(true)]
    public function testMarkupInFailureDetailsAndTransportName()
    {
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        $envelope = new Envelope((object) ['payload' => '<info>val</info></error>'], [
            new TransportMessageIdStamp('id<info>'),
            new SentToFailureTransportStamp('async<info>'),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new \RuntimeException('Failed with <info>markup</info> and </error>')),
        ]);

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects($this->once())->method('all')->willReturn([$envelope]);
        $receiver->expects($this->once())->method('find')->with('id<info>')->willReturn($envelope);

        $command = new FailedMessagesShowCommand('failure<info>', new ServiceLocator(['failure<info>' => static fn () => $receiver]));

        $tester = new CommandTester($command);
        $tester->execute(['--class-filter' => 'stdClass'], ['decorated' => false]);
        $display = $tester->getDisplay(true);
        $this->assertStringContainsString('id<info>', $display);
        $this->assertStringContainsString('Failed with <info>markup</info> and </error>', $display);
        $this->assertStringContainsString('Run symfony console messenger:failed:show {id} --transport=failure<info> -vv to see message details.', $display);

        $tester->execute(['id' => 'id<info>'], ['decorated' => false, 'verbosity' => OutputInterface::VERBOSITY_VERY_VERBOSE]);
        $display = $tester->getDisplay(true);
        $this->assertMatchesRegularExpression('/Error +Failed with <info>markup<\/info> and <\/error>/', $display);
        $this->assertStringContainsString('message: "Failed with <info>markup</info> and </error>"', $display);
        $this->assertStringContainsString('async<info>', $display);
        $this->assertStringContainsString('<info>val</info></error>', $display);
        $this->assertStringContainsString('symfony console messenger:failed:retry id<info> --transport=failure<info>', $display);
    }

    private function createFailedEnvelope(int $id, string $failedAt, string $error): Envelope
    {
        return new Envelope(new \stdClass(), [
            new TransportMessageIdStamp($id),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0, new \DateTimeImmutable($failedAt)),
            ErrorDetailsStamp::create(new \RuntimeException($error)),
        ]);
    }
}
