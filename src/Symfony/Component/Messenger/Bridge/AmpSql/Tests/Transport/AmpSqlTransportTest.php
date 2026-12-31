<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\AmpSql\Tests\Transport;

use Amp\Parallel\Context\ProcessContextFactory;
use Fabpot\Amp\Sqlite\SqliteConfig;
use Fabpot\Amp\Sqlite\SqliteConnectionPool;
use Fabpot\Amp\Sqlite\SqliteConnector;
use Fabpot\Amp\Sqlite\SqliteTransactionMode;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\AmpSql\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\AmpSqlTransport;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\Backend\SqliteBackend;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Worker;

use function Amp\async;
use function Amp\delay;

final class AmpSqlTransportTest extends TestCase
{
    private string $databasePath;

    protected function setUp(): void
    {
        $this->databasePath = sys_get_temp_dir().'/symfony-amp-sql-messenger-'.bin2hex(random_bytes(8)).'.db';
    }

    protected function tearDown(): void
    {
        foreach ([$this->databasePath, $this->databasePath.'-shm', $this->databasePath.'-wal'] as $file) {
            @unlink($file);
        }
    }

    public function testSendReceiveAcknowledgeAndReject()
    {
        $transport = $this->createTransport();

        try {
            $sent = $transport->send(new Envelope(new DummyMessage('first')));
            $transport->send(new Envelope(new DummyMessage('second')));

            self::assertIsInt($sent->last(TransportMessageIdStamp::class)?->getId());
            self::assertSame(2, $transport->getMessageCount());

            /** @var list<Envelope> $received */
            $received = iterator_to_array($transport->get(2));
            self::assertSame(['first', 'second'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $received));
            self::assertSame(0, $transport->getMessageCount());

            $transport->ack($received[0]);
            $transport->reject($received[1]);

            self::assertSame([], iterator_to_array($transport->all()));
        } finally {
            $transport->close();
        }
    }

    public function testBinarySerializedBodyRoundTrips()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializedBody = "binary\0body\xff";
        $serializer->method('encode')->willReturn(['body' => $serializedBody]);
        $serializer->method('decode')->willReturnCallback(static function (array $encodedEnvelope) use ($serializedBody): Envelope {
            self::assertSame($serializedBody, $encodedEnvelope['body']);

            return new Envelope(new DummyMessage('binary'));
        });
        $transport = $this->createTransport(serializer: $serializer);

        try {
            $transport->send(new Envelope(new DummyMessage('binary')));
            $received = iterator_to_array($transport->get())[0];

            self::assertSame('binary', self::messageValue($received));
            $transport->ack($received);
        } finally {
            $transport->close();
        }
    }

    public function testNumericHeaderNameRoundTrips()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => 'body', 'headers' => ['0' => 'zero']]);
        $serializer->method('decode')->willReturnCallback(static function (array $encodedEnvelope): Envelope {
            self::assertSame(['0' => 'zero'], $encodedEnvelope['headers']);

            return new Envelope(new DummyMessage('numeric'));
        });
        $transport = $this->createTransport(serializer: $serializer);

        try {
            $transport->send(new Envelope(new DummyMessage('numeric')));
            $received = iterator_to_array($transport->get())[0];

            self::assertSame('numeric', self::messageValue($received));
            $transport->ack($received);
        } finally {
            $transport->close();
        }
    }

    public function testQueueStatsExcludeMessagesBeingHandled()
    {
        $transport = $this->createTransport();

        try {
            self::assertSame(['count' => 0, 'delayed' => 0, 'oldest_ready_age' => null], $transport->getQueueStats());
            $transport->send(new Envelope(new DummyMessage('later'), [new DelayStamp(60_000)]));
            $transport->send(new Envelope(new DummyMessage('now')));

            $stats = $transport->getQueueStats();
            self::assertSame(1, $stats['count']);
            self::assertSame(1, $stats['delayed']);
            self::assertIsInt($stats['oldest_ready_age']);
            self::assertGreaterThanOrEqual(0, $stats['oldest_ready_age']);

            self::assertCount(1, iterator_to_array($transport->get()));
            self::assertSame(['count' => 0, 'delayed' => 1, 'oldest_ready_age' => null], $transport->getQueueStats());
        } finally {
            $transport->close();
        }
    }

    public function testDelayedDelivery()
    {
        $transport = $this->createTransport();

        try {
            $transport->send(new Envelope(new DummyMessage('later'), [new DelayStamp(60_000)]));

            self::assertSame([], iterator_to_array($transport->get()));
            self::assertSame(0, $transport->getMessageCount());

            $transport->send(new Envelope(new DummyMessage('delayed'), [new DelayStamp(1000)]));
            delay(1.05);
            /** @var list<Envelope> $received */
            $received = iterator_to_array($transport->get(2));
            self::assertSame(['delayed'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $received));
            $transport->ack($received[0]);
        } finally {
            $transport->close();
        }
    }

    public function testRedeliveryAfterClaimTimeout()
    {
        $transport = $this->createTransport(['redeliver_timeout' => 0]);

        try {
            $transport->send(new Envelope(new DummyMessage('redelivered')));
            $first = iterator_to_array($transport->get())[0];
            delay(0.01);
            $second = iterator_to_array($transport->get())[0];

            self::assertSame($first->last(TransportMessageIdStamp::class)?->getId(), $second->last(TransportMessageIdStamp::class)?->getId());
            $transport->ack($second);
        } finally {
            $transport->close();
        }
    }

    public function testKeepaliveExtendsClaim()
    {
        $transport = $this->createTransport(['redeliver_timeout' => 4]);

        try {
            $transport->send(new Envelope(new DummyMessage('kept-alive')));
            $received = iterator_to_array($transport->get())[0];
            // the timings leave seconds of slack on each side: a loaded runner
            // that drifts must not push the keepalive past the initial claim,
            // nor the assertion below past the extended one
            delay(2.0);
            $transport->keepalive($received, 4);
            delay(2.5);

            self::assertSame([], iterator_to_array($transport->get()));
            $transport->ack($received);
        } finally {
            $transport->close();
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testKeepaliveFromASignalHandler()
    {
        $transport = $this->createTransport(['redeliver_timeout' => 4]);
        $asyncSignals = pcntl_async_signals(true);
        $previousHandler = pcntl_signal_get_handler(\SIGUSR1);
        $errors = [];

        try {
            $transport->send(new Envelope(new DummyMessage('kept-alive')));
            $received = iterator_to_array($transport->get())[0];
            pcntl_signal(\SIGUSR1, static function () use ($transport, $received, &$errors) {
                try {
                    $transport->keepalive($received, 4);
                } catch (TransportException $e) {
                    $errors[] = $e->getMessage();
                }
            });

            delay(2.0);
            posix_kill(getmypid(), \SIGUSR1);
            delay(2.5);

            self::assertSame([], $errors);
            self::assertSame([], iterator_to_array($transport->get()));

            // nothing runs the event loop between these requests
            posix_kill(getmypid(), \SIGUSR1);
            posix_kill(getmypid(), \SIGUSR1);

            self::assertSame(['Could not keep the AMPHP SQL message alive: the event loop is blocked.'], $errors);
            $transport->ack($received);
            self::assertNull($transport->find($received->last(TransportMessageIdStamp::class)->getId()));
        } finally {
            pcntl_signal(\SIGUSR1, $previousHandler);
            pcntl_async_signals($asyncSignals);
            $transport->close();
        }
    }

    public function testListingIncludesOnlyCurrentlyAvailableMessages()
    {
        $transport = $this->createTransport();

        try {
            $transport->send(new Envelope(new DummyMessage('claimed')));
            $transport->send(new Envelope(new DummyMessage('delayed'), [new DelayStamp(60_000)]));
            $transport->send(new Envelope(new DummyMessage('available')));
            iterator_to_array($transport->get());

            /** @var list<Envelope> $messages */
            $messages = iterator_to_array($transport->all());
            self::assertSame(['available'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $messages));
        } finally {
            $transport->close();
        }
    }

    public function testQueueIsolationAndFailureTransportOperations()
    {
        $async = $this->createTransport(['queue_name' => 'async']);
        $failed = $this->createTransport(['queue_name' => 'failed']);

        try {
            $async->send(new Envelope(new DummyMessage('async')));
            $failedMessage = $failed->send(new Envelope(new DummyMessage('failed')));
            $failedId = $failedMessage->last(TransportMessageIdStamp::class)?->getId();

            self::assertSame(1, $async->getMessageCount());
            self::assertSame(1, $failed->getMessageCount());
            $failedEnvelope = $failed->find($failedId);
            self::assertNotNull($failedEnvelope);
            self::assertSame('failed', self::messageValue($failedEnvelope));
            self::assertNull($async->find($failedId));
            /** @var list<Envelope> $failedEnvelopes */
            $failedEnvelopes = iterator_to_array($failed->all());
            self::assertSame(['failed'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $failedEnvelopes));

            $failed->reject($failedEnvelope);
            self::assertSame(0, $failed->getMessageCount());
            self::assertSame(1, $async->getMessageCount());
        } finally {
            $async->close();
            $failed->close();
        }
    }

    #[Group('transient-on-windows')]
    public function testSetupIsIdempotent()
    {
        $first = $this->createTransport(['auto_setup' => false]);
        $second = $this->createTransport(['auto_setup' => false]);

        try {
            [$firstSetup, $secondSetup] = [
                async(static fn () => $first->setup()),
                async(static fn () => $second->setup()),
            ];
            $firstSetup->await();
            $secondSetup->await();
            $first->setup();
            $first->send(new Envelope(new DummyMessage('setup')));

            self::assertSame(1, $first->getMessageCount());
        } finally {
            $first->close();
            $second->close();
        }
    }

    public function testConcurrentConsumersClaimMessageOnlyOnce()
    {
        $sender = $this->createTransport();
        $firstConsumer = $this->createTransport();
        $secondConsumer = $this->createTransport();

        try {
            $sender->setup();
            $sender->send(new Envelope(new DummyMessage('once')));
            [$first, $second] = [
                async(static fn (): array => iterator_to_array($firstConsumer->get())),
                async(static fn (): array => iterator_to_array($secondConsumer->get())),
            ];
            $firstClaims = $first->await();
            $secondClaims = $second->await();
            if (!\is_array($firstClaims) || !\is_array($secondClaims)) {
                self::fail('Expected consumers to return arrays.');
            }
            $claims = [...$firstClaims, ...$secondClaims];

            self::assertCount(1, $claims);
            self::assertInstanceOf(Envelope::class, $claims[0]);
            $sender->ack($claims[0]);
            self::assertSame(0, $sender->getMessageCount());
        } finally {
            $sender->close();
            $firstConsumer->close();
            $secondConsumer->close();
        }
    }

    public function testSendBatch()
    {
        $transport = $this->createTransport();

        try {
            $sent = $transport->sendBatch([
                'a' => new Envelope(new DummyMessage('a')),
                'b' => new Envelope(new DummyMessage('b'), [new DelayStamp(60_000)]),
                'c' => new Envelope(new DummyMessage('c')),
            ]);

            self::assertSame(['a', 'b', 'c'], array_keys($sent));
            self::assertSame('b', self::messageValue($sent['b']));
            self::assertNull($sent['a']->last(TransportMessageIdStamp::class));
            self::assertSame(2, $transport->getMessageCount());

            /** @var list<Envelope> $received */
            $received = iterator_to_array($transport->get(3));
            self::assertSame(['a', 'c'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $received));
        } finally {
            $transport->close();
        }
    }

    public function testSendBatchSplitInSeveralStatements()
    {
        $transport = $this->createTransport();

        try {
            $values = array_map(strval(...), range(1, 150));
            $transport->sendBatch(array_map(static fn (string $value) => new Envelope(new DummyMessage($value)), $values));

            /** @var list<Envelope> $messages */
            $messages = iterator_to_array($transport->all());
            self::assertSame($values, array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $messages));
        } finally {
            $transport->close();
        }
    }

    public function testListingReadsTheMessagesInBatchesInTheOrderOfTheirAvailability()
    {
        $transport = $this->createTransport();

        try {
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number)), range(1, 150)));
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number), [new DelayStamp(-60_000)]), range(151, 250)));

            /** @var list<Envelope> $messages */
            $messages = iterator_to_array($transport->all(), false);
            self::assertSame(array_map(strval(...), [...range(151, 250), ...range(1, 150)]), array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $messages));
        } finally {
            $transport->close();
        }
    }

    public function testListingReadsTheMessagesBatchByBatch()
    {
        $transport = $this->createTransport();

        try {
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number)), range(1, 150)));

            /** @var list<Envelope> $messages */
            $messages = iterator_to_array($transport->all(), false);
            $listing = $transport->all();
            self::assertInstanceOf(\Generator::class, $listing);
            self::assertSame('1', self::messageValue($listing->current()));

            $transport->reject($messages[149]);
            $transport->send(new Envelope(new DummyMessage('151')));

            self::assertSame(array_map(strval(...), range(1, 149)), array_map(static fn (Envelope $envelope) => self::messageValue($envelope), iterator_to_array($listing, false)));
        } finally {
            $transport->close();
        }
    }

    public function testListingEndsWhenEachListedMessageIsSentAgain()
    {
        $transport = $this->createTransport();

        try {
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number)), range(1, 150)));

            $messages = [];
            foreach ($transport->all() as $envelope) {
                $messages[] = self::messageValue($envelope);

                if (300 === \count($messages)) {
                    break;
                }

                $transport->send(new Envelope($envelope->getMessage()));
            }

            self::assertSame(array_map(strval(...), range(1, 150)), $messages);
        } finally {
            $transport->close();
        }
    }

    public function testListingDoesNotListTheMessagesSentDuringTheListing()
    {
        $transport = $this->createTransport();

        try {
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number), [new DelayStamp(-60_000)]), range(1, 150)));

            $messages = [];
            foreach ($transport->all() as $envelope) {
                $messages[] = self::messageValue($envelope);

                if (300 === \count($messages)) {
                    break;
                }

                $transport->send(new Envelope($envelope->getMessage(), [new DelayStamp(-60_000)]));
            }

            self::assertSame(array_map(strval(...), range(1, 150)), $messages);
        } finally {
            $transport->close();
        }
    }

    public function testListingDoesNotListAgainTheMessagesReceivedDuringTheListing()
    {
        $transport = $this->createTransport(['redeliver_timeout' => 0]);

        try {
            $transport->send(new Envelope(new DummyMessage('first')));
            $transport->send(new Envelope(new DummyMessage('second')));

            $listing = $transport->all();
            self::assertInstanceOf(\Generator::class, $listing);
            self::assertSame('first', self::messageValue($listing->current()));

            iterator_to_array($transport->get(2));
            delay(0.1);

            self::assertSame(['first', 'second'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), iterator_to_array($listing, false)));
        } finally {
            $transport->close();
        }
    }

    public function testListingListsTheMessagesWhoseDeliveryTimedOutLast()
    {
        $transport = $this->createTransport(['redeliver_timeout' => 0]);

        try {
            $transport->send(new Envelope(new DummyMessage('timed out')));
            $transport->send(new Envelope(new DummyMessage('first')));
            $transport->send(new Envelope(new DummyMessage('second')));
            iterator_to_array($transport->get());
            delay(0.1);

            /** @var list<Envelope> $messages */
            $messages = iterator_to_array($transport->all(), false);
            self::assertSame(['first', 'second', 'timed out'], array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $messages));
        } finally {
            $transport->close();
        }
    }

    public function testListingListsTheMessagesWhoseDeliveryTimedOutByDeliveryDate()
    {
        $transport = $this->createTransport(['redeliver_timeout' => 0]);

        try {
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number)), range(1, 100)));
            $transport->sendBatch(array_map(static fn (int $number) => new Envelope(new DummyMessage((string) $number), [new DelayStamp(-60_000)]), range(101, 150)));
            $received = [];
            foreach ($transport->get(150) as $envelope) {
                $received[self::messageValue($envelope)] = $envelope;
            }
            foreach (['3', '2', '1'] as $value) {
                delay(0.01);
                $transport->keepalive($received[$value]);
            }
            delay(0.1);

            /** @var list<Envelope> $messages */
            $messages = iterator_to_array($transport->all(), false);
            self::assertSame(array_map(strval(...), [...range(101, 150), ...range(4, 100), 3, 2, 1]), array_map(static fn (Envelope $envelope) => self::messageValue($envelope), $messages));
        } finally {
            $transport->close();
        }
    }

    public function testReleaseMakesTheMessagesAvailableAgain()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport();

        try {
            foreach (['first', 'second', 'third'] as $value) {
                $transport->send(new Envelope(new DummyMessage($value)));
            }
            $received = iterator_to_array($transport->get(3));

            $transport->release($received[1]);
            $transport->release($received[2]);

            self::assertSame(['second', 'third'], array_map(self::messageValue(...), iterator_to_array($other->get(3))));
        } finally {
            $transport->close();
            $other->close();
        }
    }

    public function testReleaseAfterAKeepalive()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport();

        try {
            $transport->send(new Envelope(new DummyMessage('kept-alive')));
            $received = iterator_to_array($transport->get())[0];
            delay(0.01);
            $transport->keepalive($received);

            $transport->release($received);

            self::assertSame(['kept-alive'], array_map(self::messageValue(...), iterator_to_array($other->get())));
        } finally {
            $transport->close();
            $other->close();
        }
    }

    public function testLateKeepaliveAndReleasePreserveAnotherConsumersClaim()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport(['redeliver_timeout' => 0]);
        $third = $this->createTransport();

        try {
            $transport->send(new Envelope(new DummyMessage('redelivered')));
            $received = iterator_to_array($transport->get())[0];
            delay(0.01);
            $receivedByOther = iterator_to_array($other->get())[0];

            $transport->keepalive($received);
            $transport->release($received);

            self::assertSame([], iterator_to_array($third->get()));

            $other->keepalive($receivedByOther);
            $other->release($receivedByOther);

            self::assertSame(['redelivered'], array_map(self::messageValue(...), iterator_to_array($third->get())));
        } finally {
            $transport->close();
            $other->close();
            $third->close();
        }
    }

    public function testReleasingTwiceDoesNotReleaseTheNextDelivery()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport();
        $third = $this->createTransport();

        try {
            $transport->send(new Envelope(new DummyMessage('once')));
            $received = iterator_to_array($transport->get())[0];
            $transport->release($received);
            self::assertCount(1, iterator_to_array($other->get()));

            $transport->release($received);

            self::assertSame([], iterator_to_array($third->get()));
        } finally {
            $transport->close();
            $other->close();
            $third->close();
        }
    }

    public function testReleaseIgnoresAMessageTheConnectionDidNotReceive()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport();

        try {
            $transport->send(new Envelope(new DummyMessage('received by other')));
            $receivedByOther = iterator_to_array($other->get())[0];

            $transport->release($receivedByOther);

            self::assertSame([], iterator_to_array($transport->get()));
        } finally {
            $transport->close();
            $other->close();
        }
    }

    public function testKeepaliveRenewsAMessageTheConnectionDidNotReceive()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport();

        try {
            $id = $transport->send(new Envelope(new DummyMessage('kept-alive')))->last(TransportMessageIdStamp::class)?->getId();
            $receivedByOther = iterator_to_array($other->get())[0];
            $deliveredAt = $this->getDeliveredAt($id);
            delay(0.01);

            $transport->keepalive($receivedByOther);

            self::assertGreaterThan($deliveredAt, $this->getDeliveredAt($id));
        } finally {
            $transport->close();
            $other->close();
        }
    }

    public function testAWorkerStoppingMidBatchLeavesTheRestAvailable()
    {
        $transport = $this->createTransport();
        $other = $this->createTransport();

        try {
            foreach (['first', 'second', 'third'] as $value) {
                $transport->send(new Envelope(new DummyMessage($value)));
            }
            $dispatcher = new EventDispatcher();
            $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

            (new Worker(['async' => $transport], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);

            self::assertSame(['second', 'third'], array_map(self::messageValue(...), iterator_to_array($other->get(3))));
        } finally {
            $transport->close();
            $other->close();
        }
    }

    private function getDeliveredAt(int|string|null $id): int|string
    {
        $connection = (new SqliteConnector(new ProcessContextFactory(null, [], null, 30)))->connect(new SqliteConfig($this->databasePath));

        try {
            return $connection->execute('SELECT delivered_at FROM messenger_amp_messages WHERE id = ?', [$id])->fetchRow()['delivered_at'];
        } finally {
            $connection->close();
        }
    }

    private static function messageValue(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        self::assertInstanceOf(DummyMessage::class, $message);

        return $message->getValue();
    }

    /**
     * @param array{auto_setup?: bool, queue_name?: string, redeliver_timeout?: int, table_name?: string} $options
     */
    private function createTransport(array $options = [], ?SerializerInterface $serializer = null): AmpSqlTransport
    {
        $options += [
            'auto_setup' => true,
            'queue_name' => 'default',
            'redeliver_timeout' => 3600,
            'table_name' => 'messenger_amp_messages',
        ];
        $config = (new SqliteConfig($this->databasePath))
            ->withBusyTimeout(30000)
            ->withTransactionMode(SqliteTransactionMode::Immediate);
        $connector = new SqliteConnector(new ProcessContextFactory(childConnectTimeout: 30));
        $pool = new SqliteConnectionPool($config, 2, connector: $connector, transactionIsolation: SqliteTransactionMode::Immediate);

        return new AmpSqlTransport(new Connection(static fn () => $pool, new SqliteBackend(), $options), $serializer ?? new PhpSerializer());
    }
}
