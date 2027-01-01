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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Command\StatsCommand;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueStatsAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\TransportPauser;

/**
 * @author Kévin Thérage <therage.kevin@gmail.com>
 */
class StatsCommandTest extends TestCase
{
    private StatsCommand $command;

    protected function setUp(): void
    {
        $messageCountableTransport = $this->createStub(MessageCountAwareInterface::class);
        $messageCountableTransport->method('getMessageCount')->willReturn(6);

        $simpleTransport = $this->createStub(TransportInterface::class);

        // mock a service locator
        $serviceLocator = $this->createStub(ServiceLocator::class);
        $serviceLocator
            ->method('get')
            ->willReturnCallback(static function (string $transportName) use ($messageCountableTransport, $simpleTransport) {
                if (\in_array($transportName, ['message_countable', 'another_message_countable'], true)) {
                    return $messageCountableTransport;
                }

                return $simpleTransport;
            });
        $serviceLocator
            ->method('has')
            ->willReturnCallback(static fn (string $transportName) => \in_array($transportName, ['message_countable', 'simple', 'another_message_countable'], true))
        ;

        $this->command = new StatsCommand($serviceLocator, [
            'message_countable',
            'simple',
            'another_message_countable',
            'unexisting',
        ]);
    }

    public function testQueueStats()
    {
        $transport = $this->createMock(QueueStatsAwareInterface::class);
        $transport->expects($this->never())->method('getMessageCount');
        $transport->method('getQueueStats')->willReturn(['count' => 3, 'delayed' => 2, 'oldest_ready_age' => 75, 'in_flight' => 4]);
        $command = new StatsCommand(new ServiceLocator(['orders' => static fn () => $transport]), ['orders']);
        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertMatchesRegularExpression('/orders\s+3\s+75 s\s+2\s+4/', $tester->getDisplay());

        $tester->execute(['--format' => 'json']);
        $this->assertJsonStringEqualsJsonString('{"transports":{"orders":{"count":3,"delayed":2,"oldest_ready_age":75,"in_flight":4}}}', $tester->getDisplay());
    }

    public function testQueueStatsWithAFigureTheTransportCannotProvide()
    {
        $transport = $this->createStub(QueueStatsAwareInterface::class);
        $transport->method('getQueueStats')->willReturn(['count' => 3, 'delayed' => 2]);
        $tester = new CommandTester(new StatsCommand(new ServiceLocator(['orders' => static fn () => $transport]), ['orders']));
        $tester->execute([]);

        $this->assertMatchesRegularExpression('/orders\s+3\s+-\s+2\s+-/', $tester->getDisplay());

        $tester->execute(['--format' => 'json']);
        $this->assertJsonStringEqualsJsonString('{"transports":{"orders":{"count":3,"delayed":2}}}', $tester->getDisplay());
    }

    public function testWithoutArgument()
    {
        $tester = new CommandTester($this->command);
        $tester->execute([]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString('[WARNING] The "unexisting" transport does not exist.', $display);
        $this->assertStringContainsString('message_countable           6', $display);
        $this->assertStringContainsString('another_message_countable   6', $display);
        $this->assertStringContainsString('! [NOTE] Unable to get message count for the following transports: "simple".', $display);
    }

    public function testPausedTransports()
    {
        $transportLocator = new ServiceLocator([
            'async' => fn () => $this->createStub(MessageCountAwareInterface::class),
            'emails' => fn () => $this->createStub(MessageCountAwareInterface::class),
        ]);
        $pauser = new TransportPauser(new ArrayAdapter(), ['async', 'emails']);
        $pauser->pause('emails');

        $tester = new CommandTester(new StatsCommand($transportLocator, ['async', 'emails'], $pauser));
        $tester->execute([]);
        $this->assertStringContainsString('! [NOTE] The workers skip the following paused transports: "emails".', $tester->getDisplay());

        $tester->execute(['--format' => 'json']);
        $this->assertSame([
            'transports' => ['async' => ['count' => 0], 'emails' => ['count' => 0]],
            'paused_transports' => ['emails'],
        ], json_decode($tester->getDisplay(), true));

        $tester->execute(['transport_names' => ['async']]);
        $this->assertStringNotContainsString('paused', $tester->getDisplay());
    }

    public function testWithoutArgumentJsonFormat()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['--format' => 'json']);
        $display = $tester->getDisplay();

        $this->assertJsonStringEqualsJsonString('{
    "transports": {
        "message_countable": {"count": 6},
        "another_message_countable": {"count": 6}
    },
    "uncountable_transports": [
        "simple"
    ]
}', $display);
    }

    public function testWithOneExistingMessageCountableTransport()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['message_countable']]);
        $display = $tester->getDisplay();

        $this->assertStringNotContainsString('[WARNING] The "unexisting" transport does not exist.', $display);
        $this->assertStringContainsString('message_countable   6', $display);
        $this->assertStringNotContainsString('another_message_countable', $display);
        $this->assertStringNotContainsString(' ! [NOTE] Unable to get message count for the following transports: "simple".', $display);
    }

    public function testWithOneExistingMessageCountableTransportJsonFormat()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['message_countable'], '--format' => 'json']);
        $display = $tester->getDisplay();

        $this->assertJsonStringEqualsJsonString('{
    "transports": {
        "message_countable": {"count": 6}
    }
}', $display);
    }

    public function testWithMultipleExistingMessageCountableTransport()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['message_countable', 'another_message_countable']]);
        $display = $tester->getDisplay();

        $this->assertStringNotContainsString('[WARNING] The "unexisting" transport does not exist.', $display);
        $this->assertStringContainsString('message_countable           6', $display);
        $this->assertStringContainsString('another_message_countable   6', $display);
        $this->assertStringNotContainsString('! [NOTE] Unable to get message count for the following transports: "simple".', $display);
    }

    public function testWithMultipleExistingMessageCountableTransportJsonFormat()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['message_countable', 'another_message_countable'], '--format' => 'json']);
        $display = $tester->getDisplay();

        $this->assertJsonStringEqualsJsonString('{
    "transports": {
        "message_countable": {"count": 6},
        "another_message_countable": {"count": 6}
    }
}', $display);
    }

    public function testWithNotMessageCountableTransport()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['simple']]);
        $display = $tester->getDisplay();

        $this->assertStringNotContainsString('[WARNING] The "unexisting" transport does not exist.', $display);
        $this->assertStringNotContainsString('message_countable', $display);
        $this->assertStringNotContainsString('another_message_countable', $display);
        $this->assertStringContainsString('! [NOTE] Unable to get message count for the following transports: "simple".', $display);
    }

    public function testWithNotExistingTransport()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['unexisting']]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString('[WARNING] The "unexisting" transport does not exist.', $display);
        $this->assertStringNotContainsString('message_countable', $display);
        $this->assertStringNotContainsString('another_message_countable', $display);
        $this->assertStringNotContainsString('! [NOTE] Unable to get message count for the following transports: "simple".', $display);
    }

    public function testTableOutputGoesToStdout()
    {
        $tester = new CommandTester($this->command);
        $tester->execute([], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('Transport', $stdout);
        $this->assertStringContainsString('message_countable', $stdout);

        $this->assertStringContainsString('[WARNING]', $stderr);
        $this->assertStringContainsString('[NOTE]', $stderr);
        $this->assertStringNotContainsString('Transport', $stderr);
    }

    public function testWarningsGoToStderrWithSpecificTransport()
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['transport_names' => ['message_countable']], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('message_countable', $stdout);
        $this->assertStringNotContainsString('[WARNING]', $stderr);
        $this->assertStringNotContainsString('Transport', $stderr);
    }

    public function testWithMarkupInTransportNameJsonFormat()
    {
        $messageCountableTransport = $this->createStub(MessageCountAwareInterface::class);
        $messageCountableTransport->method('getMessageCount')->willReturn(3);

        $serviceLocator = $this->createStub(ServiceLocator::class);
        $serviceLocator->method('get')->willReturn($messageCountableTransport);
        $serviceLocator->method('has')->willReturn(true);

        $command = new StatsCommand($serviceLocator, ['transport<info>']);
        $tester = new CommandTester($command);
        $tester->execute(['--format' => 'json'], ['decorated' => true]);
        $display = $tester->getDisplay();

        $this->assertSame(0, $tester->getStatusCode());
        $data = json_decode($display, true);
        $this->assertIsArray($data);
        $this->assertSame(['count' => 3], $data['transports']['transport<info>']);
    }

    public function testWithMarkupInTransportNameTextFormat()
    {
        $messageCountableTransport = $this->createStub(MessageCountAwareInterface::class);
        $messageCountableTransport->method('getMessageCount')->willReturn(3);

        $serviceLocator = $this->createStub(ServiceLocator::class);
        $serviceLocator->method('get')->willReturn($messageCountableTransport);
        $serviceLocator->method('has')->willReturn(true);

        $command = new StatsCommand($serviceLocator, ['transport<info>']);
        $tester = new CommandTester($command);
        $tester->execute([], ['decorated' => false]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('transport<info>', $tester->getDisplay());
    }

    public function testWithMarkupInTransportNameTextFormatWarningAndNote()
    {
        $serviceLocator = $this->createStub(ServiceLocator::class);
        $serviceLocator->method('get')->willReturn($this->createStub(TransportInterface::class));
        $serviceLocator->method('has')->willReturnCallback(static fn (string $transportName) => 'uncountable<info>' === $transportName);

        $command = new StatsCommand($serviceLocator, ['missing<info>', 'uncountable<info>']);
        $tester = new CommandTester($command);
        $tester->execute([], ['decorated' => false]);
        $display = $tester->getDisplay();

        $this->assertStringContainsString('[WARNING] The "missing<info>" transport does not exist.', $display);
        $this->assertStringContainsString('"uncountable<info>".', $display);
    }

    public function testWithInvalidUtf8InTransportNameJsonFormat()
    {
        $messageCountableTransport = $this->createStub(MessageCountAwareInterface::class);
        $messageCountableTransport->method('getMessageCount')->willReturn(3);

        $serviceLocator = $this->createStub(ServiceLocator::class);
        $serviceLocator->method('get')->willReturn($messageCountableTransport);
        $serviceLocator->method('has')->willReturn(true);

        $command = new StatsCommand($serviceLocator, ["transport\xFF"]);
        $tester = new CommandTester($command);
        $tester->execute(['--format' => 'json'], ['decorated' => false]);

        $this->assertSame(['transports' => ["transport\u{FFFD}" => ['count' => 3]]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }
}
