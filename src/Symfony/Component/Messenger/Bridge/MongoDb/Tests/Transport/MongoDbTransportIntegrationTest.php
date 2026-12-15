<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\MongoDb\Tests\Transport;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\MongoDb\Stamp\MongoDbReceivedStamp;
use Symfony\Component\Messenger\Bridge\MongoDb\Stamp\MongoDbSessionStamp;
use Symfony\Component\Messenger\Bridge\MongoDb\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\MongoDb\Transport\Connection;
use Symfony\Component\Messenger\Bridge\MongoDb\Transport\MongoDbTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

#[RequiresPhpExtension('mongodb')]
#[Group('integration')]
class MongoDbTransportIntegrationTest extends TestCase
{
    private const DATABASE = 'messenger_tests';

    private Client $client;
    private Connection $connection;
    private MongoDbTransport $transport;

    protected function setUp(): void
    {
        if (!class_exists(Client::class)) {
            $this->markTestSkipped('The "mongodb/mongodb" package is required.');
        }

        $clientClass = new \ReflectionClass(Client::class);
        if ($clientClass->isAbstract()) {
            self::fail(\sprintf('MongoDB\Client is shadowed by the test stub "%s".', $clientClass->getFileName()));
        }

        $this->client = new Client(getenv('MONGODB_URI') ?: 'mongodb://localhost:27017', ['serverSelectionTimeoutMS' => 3000]);

        try {
            $this->client->getDatabase(self::DATABASE)->command(['ping' => 1]);
        } catch (\Throwable) {
            $this->markTestSkipped('MongoDB server not found.');
        }

        $this->connection = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, [], $this->client);
        $this->connection->deleteAll();
        $this->transport = new MongoDbTransport($this->connection, new PhpSerializer());
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->deleteAll();
        }
    }

    public function testSendGetAckRoundtrip()
    {
        $sentEnvelope = $this->transport->send(new Envelope(new DummyMessage('Hi')));
        $this->assertNotNull($sentEnvelope->last(TransportMessageIdStamp::class));
        $this->assertSame(1, $this->transport->getMessageCount());

        $envelopes = iterator_to_array($this->transport->get());
        $this->assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        $this->assertInstanceOf(DummyMessage::class, $message);
        $this->assertSame('Hi', $message->getMessage());

        // the message is locked for other consumers while it is handled
        $this->assertSame(0, iterator_count($this->transport->get()));

        $this->transport->ack($envelopes[0]);
        $this->assertSame(0, $this->transport->getMessageCount());
    }

    public function testReject()
    {
        $this->transport->send(new Envelope(new DummyMessage('Hi')));

        $envelopes = iterator_to_array($this->transport->get());
        $this->assertCount(1, $envelopes);

        $this->transport->reject($envelopes[0]);
        $this->assertSame(0, $this->transport->getMessageCount());
    }

    public function testSendWithDelay()
    {
        $this->transport->send(new Envelope(new DummyMessage('Later'), [new DelayStamp(60000)]));

        $this->assertSame(0, $this->transport->getMessageCount());
        $this->assertSame(0, iterator_count($this->transport->get()));
    }

    public function testMessageIsRedeliveredAfterTheRedeliverTimeout()
    {
        $this->transport->send(new Envelope(new DummyMessage('Hi')));

        $this->assertSame(1, iterator_count($this->transport->get()));
        $this->assertSame(0, iterator_count($this->transport->get()));

        $impatientConnection = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['redeliver_timeout' => 0], $this->client);
        $impatientTransport = new MongoDbTransport($impatientConnection, new PhpSerializer());

        usleep(2000);
        $this->assertSame(1, iterator_count($impatientTransport->get()));
    }

    public function testKeepaliveRenewsTheLease()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $otherConsumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());

        $consumer->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($consumer->get());
        $this->assertCount(1, $envelopes);

        $clock->sleep(4);
        $consumer->keepalive($envelopes[0], 5);

        $clock->sleep(4);
        $this->assertSame(0, iterator_count($otherConsumer->get()));

        $clock->sleep(2);
        $this->assertSame(1, iterator_count($otherConsumer->get()));
    }

    public function testKeepaliveDoesNotRenewTheLeaseOfAMessageClaimedByAnotherConsumer()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $otherConnection = $this->createConnection($clock);

        $consumer->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($consumer->get());
        $this->assertCount(1, $envelopes);

        $clock->sleep(6);
        $this->assertNotNull($otherConnection->get());
        $reclaimedAt = new UTCDateTime($clock->now());

        $clock->sleep(1);
        $consumer->keepalive($envelopes[0]);

        $document = $this->client->getCollection(self::DATABASE, 'messenger_messages')->findOne(['_id' => new ObjectId($envelopes[0]->last(MongoDbReceivedStamp::class)->getId())]);
        $this->assertSame($otherConnection->getUniqueId(), $document['deliveredTo']);
        $this->assertEquals($reclaimedAt, $document['deliveredAt']);
    }

    public function testKeepaliveDoesNotRecreateAnAcknowledgedMessage()
    {
        $this->transport->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($this->transport->get());
        $this->assertCount(1, $envelopes);
        $this->transport->ack($envelopes[0]);

        $this->transport->keepalive($envelopes[0]);

        $this->assertNull($this->transport->find($envelopes[0]->last(MongoDbReceivedStamp::class)->getId()));
    }

    public function testKeepaliveThrowsWhenTheIntervalIsLongerThanTheRedeliverTimeout()
    {
        $consumer = new MongoDbTransport($this->createConnection(new MockClock()), new PhpSerializer());
        $consumer->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($consumer->get());
        $this->assertCount(1, $envelopes);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('MongoDB redeliver_timeout (5s) cannot be smaller than the keepalive interval (10s).');

        $consumer->keepalive($envelopes[0], 10);
    }

    public function testReleaseMakesTheMessagesAvailableAgain()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->sendMessages($consumer, $clock, 'first', 'second', 'third');
        $envelopes = iterator_to_array($consumer->get(3));
        $this->assertCount(3, $envelopes);

        $consumer->release($envelopes[1]);
        $consumer->release($envelopes[2]);

        $this->assertArrayHasKey('deliveredAt', $this->findDocument($envelopes[0]));
        foreach ([$envelopes[1], $envelopes[2]] as $envelope) {
            $document = $this->findDocument($envelope);
            $this->assertArrayNotHasKey('deliveredAt', $document);
            $this->assertArrayNotHasKey('deliveredTo', $document);
        }
        $otherConsumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->assertSame(['second', 'third'], $this->getMessages($otherConsumer->get(3)));
    }

    public function testReleaseMakesAMessageReceivedFromAnotherQueueAvailableAgain()
    {
        $bar = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['queue_name' => 'bar'], $this->client);
        $bar->deleteAll();

        try {
            (new MongoDbTransport($bar, new PhpSerializer()))->send(new Envelope(new DummyMessage('from-bar')));

            // the transport under test is bound to the "default" queue
            $envelopes = iterator_to_array($this->transport->getFromQueues(['bar']));
            $this->assertCount(1, $envelopes);
            $this->assertSame(0, iterator_count($this->transport->getFromQueues(['bar'])));

            $this->transport->release($envelopes[0]);

            $document = $this->findDocument($envelopes[0]);
            $this->assertSame('bar', $document['queueName']);
            $this->assertArrayNotHasKey('deliveredAt', $document);
            $this->assertArrayNotHasKey('deliveredTo', $document);
            $otherConsumer = new MongoDbTransport(Connection::fromDsn('mongodb://localhost/'.self::DATABASE, [], $this->client), new PhpSerializer());
            $this->assertSame(['from-bar'], $this->getMessages($otherConsumer->getFromQueues(['bar'])));
        } finally {
            $bar->deleteAll();
        }
    }

    public function testReleaseLeavesAMessageThatAnotherConsumerReceivedSince()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $otherConnection = $this->createConnection($clock);

        $consumer->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($consumer->get());
        $this->assertCount(1, $envelopes);

        $clock->sleep(6);
        $this->assertNotNull($otherConnection->get());
        $reclaimedAt = new UTCDateTime($clock->now());

        $consumer->release($envelopes[0]);

        $document = $this->findDocument($envelopes[0]);
        $this->assertSame($otherConnection->getUniqueId(), $document['deliveredTo']);
        $this->assertEquals($reclaimedAt, $document['deliveredAt']);
        $this->assertNull($this->createConnection($clock)->get());
    }

    public function testReleasingAMessageTwiceDoesNotReleaseItsNextDelivery()
    {
        $otherConnection = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, [], $this->client);
        $this->transport->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($this->transport->get());
        $this->assertCount(1, $envelopes);
        $this->transport->release($envelopes[0]);

        $this->assertNotNull($otherConnection->get());

        $this->transport->release($envelopes[0]);

        $this->assertSame($otherConnection->getUniqueId(), $this->findDocument($envelopes[0])['deliveredTo']);
        $this->assertSame(0, iterator_count($this->transport->get()));
    }

    public function testReleaseAfterAKeepalive()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());

        $consumer->send(new Envelope(new DummyMessage('Hi')));
        $envelopes = iterator_to_array($consumer->get());
        $this->assertCount(1, $envelopes);

        $clock->sleep(4);
        $consumer->keepalive($envelopes[0]);
        $consumer->release($envelopes[0]);

        $this->assertArrayNotHasKey('deliveredAt', $this->findDocument($envelopes[0]));
        $this->assertNotNull($this->createConnection($clock)->get());
    }

    public function testReleaseDoesNothingForAcknowledgedAndRejectedMessages()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->sendMessages($consumer, $clock, 'first', 'second', 'third');
        $envelopes = iterator_to_array($consumer->get(3));
        $this->assertCount(3, $envelopes);
        $consumer->ack($envelopes[0]);
        $consumer->reject($envelopes[1]);

        foreach ($envelopes as $envelope) {
            $consumer->release($envelope);
        }

        $this->assertNull($this->findDocument($envelopes[0]));
        $this->assertNull($this->findDocument($envelopes[1]));
        $this->assertSame(['third'], $this->getMessages($consumer->all()));
    }

    public function testAWorkerThatStopsInTheMiddleOfABatchLeavesTheRestAvailable()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->sendMessages($consumer, $clock, 'first', 'second', 'third');
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        (new Worker(['mongodb' => $consumer], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);

        $otherConsumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->assertSame(['second', 'third'], $this->getMessages($otherConsumer->get(3)));
    }

    public function testAWorkerThatFailsInTheMiddleOfABatchKeepsTheMessageItFailedOnHidden()
    {
        $clock = new MockClock();
        $consumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->sendMessages($consumer, $clock, 'first', 'second', 'third');
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) {
            if ('second' === $event->getEnvelope()->getMessage()->getMessage()) {
                throw new \LogicException('A listener failed.');
            }
        });

        try {
            (new Worker(['mongodb' => $consumer], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);
            $this->fail('The worker should fail.');
        } catch (\LogicException) {
        }

        $documents = $this->client->getCollection(self::DATABASE, 'messenger_messages')->find(['queueName' => 'default'], ['sort' => ['availableAt' => 1]])->toArray();
        $this->assertCount(2, $documents);
        $this->assertStringContainsString('second', $documents[0]['body']);
        $this->assertArrayHasKey('deliveredAt', $documents[0]);
        $this->assertStringContainsString('third', $documents[1]['body']);
        $this->assertArrayNotHasKey('deliveredAt', $documents[1]);
        $otherConsumer = new MongoDbTransport($this->createConnection($clock), new PhpSerializer());
        $this->assertSame(['third'], $this->getMessages($otherConsumer->get(3)));
    }

    public function testAllAndFind()
    {
        $this->transport->send(new Envelope(new DummyMessage('First')));
        $sentEnvelope = $this->transport->send(new Envelope(new DummyMessage('Second')));

        $envelopes = iterator_to_array($this->transport->all());
        $this->assertCount(2, $envelopes);
        $this->assertSame(['First', 'Second'], array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes));

        $this->assertSame(1, iterator_count($this->transport->all(1)));

        $foundEnvelope = $this->transport->find($sentEnvelope->last(TransportMessageIdStamp::class)->getId());
        $this->assertNotNull($foundEnvelope);
        $this->assertSame('Second', $foundEnvelope->getMessage()->getMessage());
    }

    public function testSendWithSession()
    {
        $envelope = new Envelope(new DummyMessage('Hi'), [new MongoDbSessionStamp($this->client->startSession())]);

        $this->transport->send($envelope);

        $this->assertSame(1, $this->transport->getMessageCount());
    }

    public function testSendBatch()
    {
        $inserts = $this->countInserts(function () use (&$envelopes) {
            $envelopes = $this->transport->sendBatch([
                'a' => new Envelope(new DummyMessage('First')),
                'b' => new Envelope(new DummyMessage('Later'), [new DelayStamp(60000)]),
                'c' => new Envelope(new DummyMessage('Second')),
            ]);
        });

        $this->assertSame(1, $inserts);
        $this->assertSame(['a', 'b', 'c'], array_keys($envelopes));
        $this->assertSame('Later', $this->transport->find($envelopes['b']->last(TransportMessageIdStamp::class)->getId())?->getMessage()->getMessage());
        $this->assertSame(2, $this->transport->getMessageCount());
        $this->assertSame(['First', 'Second'], array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), iterator_to_array($this->transport->all(), false)));
    }

    public function testSendBatchInsertsTheMessagesOfEachSessionTogether()
    {
        $session = $this->client->startSession();

        $inserts = $this->countInserts(fn () => $this->transport->sendBatch([
            new Envelope(new DummyMessage('a')),
            new Envelope(new DummyMessage('b'), [new MongoDbSessionStamp($session)]),
            new Envelope(new DummyMessage('c'), [new MongoDbSessionStamp($session)]),
            new Envelope(new DummyMessage('d')),
        ]));

        $this->assertSame(3, $inserts);
        $this->assertSame(['a', 'b', 'c', 'd'], array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), iterator_to_array($this->transport->all(), false)));
    }

    public function testSendBatchReportsTheMessagesTheServerRejected()
    {
        $connection = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['collection' => 'messenger_unique_bodies'], $this->client);
        $collection = $this->client->getCollection(self::DATABASE, 'messenger_unique_bodies');
        $collection->drop();
        $collection->createIndex(['body' => 1], ['unique' => true]);

        try {
            $transport = new MongoDbTransport($connection, new PhpSerializer());
            $transport->send($duplicate = new Envelope(new DummyMessage('b')));

            try {
                $transport->sendBatch(['a' => new Envelope(new DummyMessage('a')), 'b' => $duplicate, 'c' => new Envelope(new DummyMessage('c'))]);
                $this->fail('An exception should have been thrown.');
            } catch (BatchSendFailedException $e) {
                $this->assertSame(['a', 'c'], array_keys($e->getEnvelopes()));
                $this->assertSame(['b'], array_keys($e->getExceptions()));
                $this->assertInstanceOf(TransportException::class, $e->getExceptions()['b']);
                $this->assertStringContainsString('E11000', $e->getExceptions()['b']->getMessage());
                $this->assertSame('c', $transport->find($e->getEnvelopes()['c']->last(TransportMessageIdStamp::class)->getId())?->getMessage()->getMessage());
            }

            $this->assertSame(3, $connection->getMessageCount());
        } finally {
            $collection->drop();
        }
    }

    public function testGetFromQueuesClaimsAcrossSeveralQueuesWithASingleRequest()
    {
        $foo = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['queue_name' => 'foo'], $this->client);
        $bar = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['queue_name' => 'bar'], $this->client);
        $foo->deleteAll();
        $bar->deleteAll();

        try {
            $serializer = new PhpSerializer();
            (new MongoDbTransport($foo, $serializer))->send(new Envelope(new DummyMessage('from-foo')));
            usleep(2000);
            (new MongoDbTransport($bar, $serializer))->send(new Envelope(new DummyMessage('from-bar')));

            $this->assertSame(2, $this->client->getCollection(self::DATABASE, 'messenger_messages')
                ->countDocuments(['queueName' => ['$in' => ['foo', 'bar']]]));

            // the transport under test is bound to the "default" queue
            $envelopes = iterator_to_array($this->transport->getFromQueues(['foo', 'bar'], 2));

            $this->assertCount(2, $envelopes);
            $this->assertSame(
                ['from-foo', 'from-bar'],
                array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes)
            );

            foreach ($envelopes as $envelope) {
                $this->transport->ack($envelope);
            }
        } finally {
            $foo->deleteAll();
            $bar->deleteAll();
        }
    }

    public function testRetryIsSentBackToTheQueueTheMessageWasReceivedFrom()
    {
        $bar = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['queue_name' => 'bar'], $this->client);
        $bar->deleteAll();

        try {
            (new MongoDbTransport($bar, new PhpSerializer()))->send(new Envelope(new DummyMessage('from-bar')));

            $envelopes = iterator_to_array($this->transport->getFromQueues(['bar']));
            $this->assertCount(1, $envelopes);

            $this->transport->send($envelopes[0]->with(new RedeliveryStamp(1), new DelayStamp(100)));
            // the worker rejects the failed message right after the retry was sent
            $this->transport->reject($envelopes[0]);

            // exactly one document remains, in the queue the message was received from
            $documents = $this->client->getCollection(self::DATABASE, 'messenger_messages')
                ->find(['queueName' => 'bar'], ['typeMap' => ['root' => 'array', 'document' => 'array']])
                ->toArray();
            $this->assertCount(1, $documents);

            usleep(150_000);
            $retriedEnvelopes = iterator_to_array($this->transport->getFromQueues(['bar']));
            $this->assertCount(1, $retriedEnvelopes);
            $this->assertSame('from-bar', $retriedEnvelopes[0]->getMessage()->getMessage());
            $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($retriedEnvelopes[0]));

            $this->transport->ack($retriedEnvelopes[0]);
        } finally {
            $bar->deleteAll();
        }
    }

    public function testRejectRemovesAMessageThatWasNeverClaimed()
    {
        $failed = Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['queue_name' => 'failed'], $this->client);
        $failed->deleteAll();

        try {
            // what a failure transport holds: documents inserted by send(), never claimed
            $failedTransport = new MongoDbTransport($failed, new PhpSerializer());
            $failedTransport->send(new Envelope(new DummyMessage('to-fail')));

            // what messenger:failed:remove and the skip of messenger:failed:retry do
            $envelopes = iterator_to_array($failedTransport->all(1));
            $this->assertCount(1, $envelopes);
            $failedTransport->reject($envelopes[0]);

            $this->assertSame(0, $failed->getMessageCount());
        } finally {
            $failed->deleteAll();
        }
    }

    public function testSetupCreatesTheIndex()
    {
        $this->transport->setup();

        $indexKeys = [];
        foreach ($this->client->getCollection(self::DATABASE, 'messenger_messages')->listIndexes() as $index) {
            $indexKeys[] = $index->getKey();
        }

        $this->assertContainsEquals(['availableAt' => 1, 'queueName' => 1, 'deliveredAt' => 1], $indexKeys);
    }

    /**
     * Sends the messages with distinct availableAt values, as MongoDB does not guarantee an order between equal sort keys.
     */
    private function sendMessages(MongoDbTransport $transport, MockClock $clock, string ...$messages): void
    {
        foreach ($messages as $message) {
            $transport->send(new Envelope(new DummyMessage($message)));
            $clock->sleep(1);
        }
    }

    /**
     * @param iterable<Envelope> $envelopes
     *
     * @return list<string>
     */
    private function getMessages(iterable $envelopes): array
    {
        return array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), iterator_to_array($envelopes, false));
    }

    private function findDocument(Envelope $envelope): ?BSONDocument
    {
        return $this->client->getCollection(self::DATABASE, 'messenger_messages')->findOne(['_id' => new ObjectId($envelope->last(MongoDbReceivedStamp::class)->getId())], ['typeMap' => ['root' => BSONDocument::class]]);
    }

    private function createConnection(MockClock $clock): Connection
    {
        return Connection::fromDsn('mongodb://localhost/'.self::DATABASE, ['redeliver_timeout' => 5], $this->client, $clock);
    }

    private function countInserts(callable $callback): int
    {
        $subscriber = new class implements CommandSubscriber {
            public int $inserts = 0;

            public function commandStarted(CommandStartedEvent $event): void
            {
                if ('insert' === $event->getCommandName()) {
                    ++$this->inserts;
                }
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
            }
        };

        $this->client->getManager()->addSubscriber($subscriber);

        try {
            $callback();
        } finally {
            $this->client->getManager()->removeSubscriber($subscriber);
        }

        return $subscriber->inserts;
    }
}
