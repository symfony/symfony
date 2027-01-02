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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Command\HistoryReplayCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyHistoryStore;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

class HistoryReplayCommandTest extends TestCase
{
    private DummyHistoryStore $store;
    private HistoryReplayCommandTestBus $bus;

    protected function setUp(): void
    {
        $serializer = new PhpSerializer();
        $handledAt = new \DateTimeImmutable('2026-12-07 10:00:00');

        $this->store = new DummyHistoryStore();
        $this->store->add(new HistoryEntry(DummyMessage::class, 'orders', $handledAt, 42, 0, null, $serializer->encode(new Envelope(new DummyMessage('Hey'), [new BusNameStamp('command.bus')]))));
        $this->store->add(new HistoryEntry(DummyMessage::class, 'orders', $handledAt, 42, 1, 'RuntimeException: Failed.', $serializer->encode(new Envelope(new DummyMessage('Ho')))));
        $this->store->add(new HistoryEntry(\stdClass::class, 'orders', $handledAt, 42));
        $this->store->add(new HistoryEntry(\stdClass::class, 'orders', $handledAt, 42, 0, null, $serializer->encode(new Envelope(new DummyMessage('Hey')))));
        $this->store->add(new HistoryEntry(DummyMessage::class, 'orders', $handledAt, 42, 0, null, ['body' => 'O:8:"NotAClass":0:{}']));
        $this->bus = new HistoryReplayCommandTestBus();
    }

    public function testReplayDispatchesTheMessagesAsNewOnes()
    {
        $tester = new CommandTester(new HistoryReplayCommand($this->store, new PhpSerializer(), $this->bus));
        $tester->execute(['id' => ['1', '2', '1'], '--force' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertEquals([
            new Envelope(new DummyMessage('Hey'), [new BusNameStamp('command.bus')]),
            new Envelope(new DummyMessage('Ho')),
        ], $this->bus->envelopes);
        $this->assertStringContainsString('2 messages were dispatched again.', $tester->getDisplay(true));
    }

    public function testReplayAsksForConfirmation()
    {
        $tester = new CommandTester(new HistoryReplayCommand($this->store, new PhpSerializer(), $this->bus));

        $tester->setInputs(['no']);
        $tester->execute(['id' => ['1']]);
        $this->assertSame([], $this->bus->envelopes);

        $tester->setInputs(['yes']);
        $tester->execute(['id' => ['1']]);
        $this->assertCount(1, $this->bus->envelopes);
        $this->assertStringContainsString('The message was dispatched again.', $tester->getDisplay(true));
    }

    #[DataProvider('provideEntriesThatCannotBeReplayed')]
    public function testNoMessageIsDispatchedWhenAnEntryCannotBeReplayed(string $id, string $expectedMessage)
    {
        $tester = new CommandTester(new HistoryReplayCommand($this->store, new PhpSerializer(), $this->bus));

        try {
            $tester->execute(['id' => ['1', $id], '--force' => true]);
            $this->fail('The command must refuse to replay the entries.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
        }

        $this->assertSame([], $this->bus->envelopes);
    }

    public static function provideEntriesThatCannotBeReplayed(): iterable
    {
        yield 'unknown entry' => ['404', 'The history entry "404" was not found.'];
        yield 'message not kept' => ['3', 'The history entry "3" cannot be replayed: its message was not kept.'];
        yield 'message of another class' => ['4', 'The history entry "4" cannot be replayed: its message does not decode to "stdClass" anymore.'];
        yield 'message that does not decode' => ['5', 'The history entry "5" cannot be replayed: '];
    }
}

class HistoryReplayCommandTestBus implements MessageBusInterface
{
    /**
     * @var list<Envelope>
     */
    public array $envelopes = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        return $this->envelopes[] = Envelope::wrap($message, $stamps);
    }
}
