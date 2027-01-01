<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Tests\Transport;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Doctrine\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineDeduplicationStamp;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Messenger\Worker;

#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineIntegrationTest extends TestCase
{
    private \Doctrine\DBAL\Connection $driverConnection;
    private Connection $connection;

    protected function setUp(): void
    {
        $dsn = getenv('MESSENGER_DOCTRINE_DSN') ?: 'pdo-sqlite://:memory:';
        $params = (new DsnParser())->parse($dsn);
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $this->driverConnection = DriverManager::getConnection($params, $config);
        $this->connection = new Connection([], $this->driverConnection);
    }

    protected function tearDown(): void
    {
        $this->driverConnection->close();
    }

    #[Group('time-sensitive')]
    public function testQueueStatsMeasureTimeSinceAvailability()
    {
        ClockMock::withClockMock(1000000000);
        $transport = new DoctrineTransport($this->connection, new PhpSerializer());
        $this->assertSame(['count' => 0, 'delayed' => 0, 'oldest_ready_age' => null, 'in_flight' => 0], $transport->getQueueStats());

        $this->connection->send('in progress', []);
        $this->connection->get();
        (new Connection(['queue_name' => 'other'], $this->driverConnection))->send('unrelated', []);
        $this->connection->send('scheduled', [], 10000);
        $this->assertSame(['count' => 0, 'delayed' => 1, 'oldest_ready_age' => null, 'in_flight' => 1], $transport->getQueueStats());

        sleep(15);
        $this->connection->send('ready', []);
        $this->assertSame(['count' => 2, 'delayed' => 0, 'oldest_ready_age' => 5, 'in_flight' => 1], $transport->getQueueStats());
        $this->assertSame(2, $transport->getMessageCount());

        sleep(3585);
        $this->assertSame(['count' => 2, 'delayed' => 0, 'oldest_ready_age' => 3590, 'in_flight' => 1], $transport->getQueueStats());

        sleep(16);
        $this->assertSame(['count' => 3, 'delayed' => 0, 'oldest_ready_age' => 3616, 'in_flight' => 0], $transport->getQueueStats());
    }

    public function testDeduplicationIsScopedToTheQueueUntilAcknowledgement()
    {
        $transport = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), new PhpSerializer());
        $other = new DoctrineTransport(new Connection(['deduplicate' => true, 'queue_name' => 'other'], $this->driverConnection), new PhpSerializer());
        $envelope = new Envelope(new DummyMessage('a'));

        $this->assertNotNull($transport->send($envelope)->last(TransportMessageIdStamp::class));
        $this->assertNull($transport->send(new Envelope(new DummyMessage('a')))->last(TransportMessageIdStamp::class));
        $this->assertNotNull($other->send($envelope)->last(TransportMessageIdStamp::class));
        $this->assertSame(1, $transport->getMessageCount());
        $received = $transport->get()[0];
        $this->assertNull($transport->send($envelope)->last(TransportMessageIdStamp::class));
        $transport->ack($received);
        $this->assertNotNull($transport->send($envelope)->last(TransportMessageIdStamp::class));
    }

    public function testDeduplicationInABatchPreservesKeysAndTheFirstPayload()
    {
        $transport = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), new PhpSerializer());
        $key = new DoctrineDeduplicationStamp('customer');
        $sent = $transport->sendBatch([
            'first' => new Envelope(new DummyMessage('first'), [$key]),
            'duplicate' => new Envelope(new DummyMessage('second'), [$key]),
            'last' => new Envelope(new DummyMessage('third')),
        ]);

        $this->assertNotNull($sent['first']->last(TransportMessageIdStamp::class));
        $this->assertNull($sent['duplicate']->last(TransportMessageIdStamp::class));
        $this->assertNotNull($sent['last']->last(TransportMessageIdStamp::class));
        $this->assertSame(2, $transport->getMessageCount());
        $this->assertSame('first', $transport->get()[0]->getMessage()->getMessage());
    }

    public static function providePhpSerializers(): iterable
    {
        yield 'unsigned' => [new PhpSerializer()];
        yield 'signed' => [new SigningSerializer(new PhpSerializer(), 'secret')];
    }

    #[DataProvider('providePhpSerializers')]
    public function testDeduplicationIgnoresDeliveryAndFlowIdsButKeepsThemOnTheMessage(SerializerInterface $serializer)
    {
        $transport = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), $serializer);
        foreach (['first', 'second'] as $id) {
            $transport->send(new Envelope(new DummyMessage('a'), [new MessageIdStamp($id), new CorrelationStamp($id), new CausationStamp($id), new TransportMessageIdStamp($id)]));
        }

        $this->assertSame(1, $transport->getMessageCount());
        $received = $transport->get()[0];
        $this->assertSame('first', $received->last(MessageIdStamp::class)->getId());
        $this->assertSame('first', $received->last(CorrelationStamp::class)->getId());
        $this->assertSame('first', $received->last(CausationStamp::class)->getId());
    }

    public function testDeduplicationInASharedOutboxKeepsEachDestination()
    {
        $outbox = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), Serializer::create());
        foreach (['a', 'b', 'a'] as $name) {
            $sender = new OutboxSender(new InMemoryTransport(), $outbox, $name, 'outbox');
            $sender->send(new Envelope(new DummyMessage('a')));
            $sender->send(new Envelope(new DummyMessage('b'), [new DoctrineDeduplicationStamp('key')]));
        }

        $targets = \array_map(static fn (Envelope $envelope) => $envelope->last(OutboxStamp::class)->getTransportName(), iterator_to_array($outbox->all()));
        $this->assertEqualsCanonicalizing(['a', 'a', 'b', 'b'], $targets);
    }

    public function testDeduplicationOfMessagesForwardedFromAnOutbox()
    {
        $target = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), new PhpSerializer());
        $outbox = new InMemoryTransport(new PhpSerializer());
        $sender = new OutboxSender($target, $outbox, 'orders', 'outbox');

        foreach (['first', 'second'] as $payload) {
            $sender->send(new Envelope(new DummyMessage($payload), [new DoctrineDeduplicationStamp('order')]));
            $sender->send(new Envelope(new DummyMessage('same')));
        }

        foreach ($outbox->get(4) as $envelope) {
            $sender->send($envelope->with(new ReceivedStamp('outbox')));
        }

        $messages = \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), iterator_to_array($target->all()));
        $this->assertEqualsCanonicalizing(['first', 'same'], $messages);
    }

    public static function provideRedeliveryCounts(): iterable
    {
        yield 'deferral' => [0];
        yield 'retry' => [1];
    }

    #[DataProvider('provideRedeliveryCounts')]
    public function testDeduplicationDoesNotDiscardARetryWhileTheOriginalIsInFlight(int $count)
    {
        $transport = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), new PhpSerializer());
        $key = new DoctrineDeduplicationStamp('order');
        $transport->send(new Envelope(new DummyMessage('a'), [$key]));
        $received = $transport->get()[0];
        $transport->send($received->with($key, new RedeliveryStamp($count), new DelayStamp(60000)));
        $transport->reject($received);

        $this->assertSame(1, $transport->getQueueStats()['delayed']);
    }

    public function testEnablingDeduplicationPreservesExistingMessages()
    {
        $this->connection->send('legacy', []);
        $this->connection->send('legacy', []);

        $transport = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), new PhpSerializer());
        $transport->setup();
        $transport->setup();
        $message = new Envelope(new DummyMessage('a'));
        $transport->send($message);
        $transport->send($message);

        $this->assertSame(3, $transport->getMessageCount());
    }

    public function testDeduplicationCanBeUsedAgainAfterRejection()
    {
        $transport = new DoctrineTransport(new Connection(['deduplicate' => true], $this->driverConnection), new PhpSerializer());
        $message = new Envelope(new DummyMessage('a'));
        $transport->send($message);
        $transport->reject($transport->get()[0]);

        $this->assertNotNull($transport->send($message)->last(TransportMessageIdStamp::class));
    }

    public function testDeduplicationIsDisabledByDefault()
    {
        $transport = new DoctrineTransport($this->connection, new PhpSerializer());
        $envelope = new Envelope(new DummyMessage('a'));
        $transport->send($envelope);
        $transport->send($envelope);

        $this->assertSame(2, $transport->getMessageCount());
    }

    public function testBatchAcknowledgementsSplitLargeBatches()
    {
        $statements = [];
        $transport = new DoctrineTransport($this->createLoggedConnection($statements), new PhpSerializer());
        $transport->sendBatch(\array_map(static fn (int $i) => new Envelope(new DummyMessage((string) $i)), range(1, 101)));
        $envelopes = $transport->get(101);

        $statements = [];
        $transport->ackBatch($envelopes);

        $this->assertCount(2, $statements);
        $this->assertSame([], $this->driverConnection->fetchFirstColumn('SELECT id FROM messenger_messages'));
    }

    #[Group('time-sensitive')]
    public function testBatchAcknowledgementsRemoveMessagesThatWereDeliveredAgain()
    {
        $transport = new DoctrineTransport($this->connection, new PhpSerializer());
        $transport->send(new Envelope(new DummyMessage('first')));
        $transport->send(new Envelope(new DummyMessage('second')));
        $envelopes = $transport->get(2);

        sleep(3601);
        $other = new DoctrineTransport(new Connection([], $this->driverConnection), new PhpSerializer());
        $this->assertCount(1, $other->get());

        // slow handlers would never get rid of their messages otherwise
        $transport->ackBatch($envelopes);

        $this->assertSame([], $this->driverConnection->fetchFirstColumn('SELECT id FROM messenger_messages'));
    }

    #[Group('time-sensitive')]
    public function testBatchAcknowledgementsLeaveTheFailedChunkForRedelivery()
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $this->driverConnection->getConfiguration());
        $transport = new DoctrineTransport(new Connection([], $db), new PhpSerializer());
        $transport->sendBatch(\array_map(static fn (int $i) => new Envelope(new DummyMessage((string) $i)), range(1, 102)));
        $envelopes = $transport->get(102);
        $db->executeStatement("CREATE TRIGGER fail_last_delete BEFORE DELETE ON messenger_messages WHEN OLD.id = 102 BEGIN SELECT RAISE(ABORT, 'Delete failed'); END");

        try {
            $transport->ackBatch($envelopes);
            $this->fail('The second delete should have failed.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('Delete failed', $e->getMessage());
        }

        sleep(3601);
        $redelivered = $transport->get(102);
        $this->assertEqualsCanonicalizing(['101', '102'], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $redelivered));
    }

    public function testBatchAcknowledgementsRespectOverriddenAck()
    {
        $transport = new class($this->connection, new PhpSerializer()) extends DoctrineTransport {
            public array $acknowledged = [];

            public function ack(Envelope $envelope): void
            {
                $this->acknowledged[] = $envelope;
            }
        };
        $transport->send(new Envelope(new DummyMessage('first')));
        $transport->send(new Envelope(new DummyMessage('second')));
        $envelopes = $transport->get(2);

        $transport->ackBatch($envelopes);

        $this->assertSame($envelopes, $transport->acknowledged);
    }

    public function testConnectionSendAndGet()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $encoded = $this->connection->get();
        $this->assertEquals('{"message": "Hi"}', $encoded[0]['body']);
        $this->assertEquals(['type' => DummyMessage::class], $encoded[0]['headers']);
    }

    public function testSendRejectsHeadersWithInvalidUtf8()
    {
        $this->connection->setup();

        try {
            $this->connection->send('{}', ['type' => DummyMessage::class, 'trace' => "\xFF"]);
            $this->fail('Sending invalid headers should have failed.');
        } catch (TransportException $e) {
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
            $this->assertSame(0, $this->connection->getMessageCount());
        }
    }

    #[Group('time-sensitive')]
    public function testKeepaliveRenewsTheLease()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $encoded = $this->connection->get();
        $deliveredAt = $this->getDeliveredAt($encoded[0]['id']);

        sleep(1);
        $this->connection->keepalive($encoded[0]['id']);

        $this->assertGreaterThan($deliveredAt, $this->getDeliveredAt($encoded[0]['id']));
    }

    #[Group('time-sensitive')]
    public function testKeepaliveWhileTheConnectionIsInATransaction()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $encoded = $this->connection->get();
        $deliveredAt = $this->getDeliveredAt($encoded[0]['id']);

        sleep(1);
        $this->driverConnection->beginTransaction();
        $this->connection->keepalive($encoded[0]['id']);
        $this->driverConnection->commit();

        $this->assertGreaterThan($deliveredAt, $this->getDeliveredAt($encoded[0]['id']));
    }

    #[Group('time-sensitive')]
    public function testKeepaliveOfAMessageTheConnectionDidNotFetchRenewsTheLease()
    {
        $id = $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        (new Connection([], $this->driverConnection))->get();
        $deliveredAt = $this->getDeliveredAt($id);

        sleep(1);
        $this->connection->keepalive($id);

        $this->assertGreaterThan($deliveredAt, $this->getDeliveredAt($id));
    }

    #[Group('time-sensitive')]
    public function testALateKeepaliveLeavesAMessageThatAnotherWorkerReceivedSince()
    {
        $connection = new Connection(['redeliver_timeout' => 10], $this->driverConnection);
        $otherConnection = new Connection(['redeliver_timeout' => 10], $this->driverConnection);
        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $connection->get()[0]['id'];

        sleep(11);
        $this->assertSame($id, $otherConnection->get()[0]['id']);
        $deliveredAt = $this->getDeliveredAt($id);

        sleep(1);
        $connection->keepalive($id);
        $this->assertSame($deliveredAt, $this->getDeliveredAt($id));

        $connection->release($id);
        $this->assertSame($deliveredAt, $this->getDeliveredAt($id));
        $this->assertNull((new Connection(['redeliver_timeout' => 10], $this->driverConnection))->get());

        $otherConnection->keepalive($id);
        $this->assertGreaterThan($deliveredAt, $this->getDeliveredAt($id));
        $otherConnection->release($id);
        $this->assertNull($this->getDeliveredAt($id));
    }

    public function testReleaseMakesTheMessagesAvailableAgain()
    {
        foreach (['first', 'second', 'third'] as $message) {
            $this->connection->send('{"message": "'.$message.'"}', ['type' => DummyMessage::class]);
        }
        $encoded = $this->connection->get(3);

        $this->connection->release($encoded[1]['id']);
        $this->connection->release($encoded[2]['id']);

        $this->assertNotNull($this->getDeliveredAt($encoded[0]['id']));
        $this->assertNull($this->getDeliveredAt($encoded[1]['id']));
        $this->assertNull($this->getDeliveredAt($encoded[2]['id']));
        $this->assertSame(['{"message": "second"}', '{"message": "third"}'], array_column((new Connection([], $this->driverConnection))->get(3), 'body'));
    }

    #[Group('time-sensitive')]
    public function testReleaseLeavesAMessageThatAnotherWorkerReceivedSince()
    {
        $connection = new Connection(['redeliver_timeout' => 10], $this->driverConnection);
        $otherConnection = new Connection(['redeliver_timeout' => 10], $this->driverConnection);
        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $connection->get()[0]['id'];

        sleep(11);
        $this->assertSame($id, $otherConnection->get()[0]['id']);
        $deliveredAt = $this->getDeliveredAt($id);

        $connection->release($id);

        $this->assertSame($deliveredAt, $this->getDeliveredAt($id));
        $this->assertNull((new Connection(['redeliver_timeout' => 10], $this->driverConnection))->get());
    }

    #[Group('time-sensitive')]
    public function testReleaseAfterAKeepalive()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];
        $deliveredAt = $this->getDeliveredAt($id);

        sleep(1);
        $this->connection->keepalive($id);
        $this->assertGreaterThan($deliveredAt, $this->getDeliveredAt($id));

        $this->connection->release($id);

        $this->assertNull($this->getDeliveredAt($id));
    }

    #[Group('time-sensitive')]
    public function testReleasingAMessageTwiceDoesNotReleaseItsNextDelivery()
    {
        $otherConnection = new Connection([], $this->driverConnection);
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];
        $this->connection->release($id);

        // another worker receives the message within the same second
        $this->assertSame($id, $otherConnection->get()[0]['id']);
        $deliveredAt = $this->getDeliveredAt($id);

        $this->connection->release($id);

        $this->assertSame($deliveredAt, $this->getDeliveredAt($id));
    }

    public function testReleaseDoesNothingForAMessageTheConnectionDidNotFetch()
    {
        $id = $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        (new Connection([], $this->driverConnection))->get();
        $deliveredAt = $this->getDeliveredAt($id);

        $this->connection->release($id);

        $this->assertNotNull($deliveredAt);
        $this->assertSame($deliveredAt, $this->getDeliveredAt($id));
    }

    public function testReleaseDoesNothingForAcknowledgedAndRejectedMessages()
    {
        foreach (['first', 'second', 'third'] as $message) {
            $this->connection->send('{"message": "'.$message.'"}', ['type' => DummyMessage::class]);
        }
        $encoded = $this->connection->get(3);
        $this->assertTrue($this->connection->ack($encoded[0]['id']));
        $this->assertTrue($this->connection->reject($encoded[1]['id']));

        foreach ($encoded as $doctrineEnvelope) {
            $this->connection->release($doctrineEnvelope['id']);
        }

        $this->assertSame([['{"message": "third"}', null]], $this->driverConnection->fetchAllNumeric('SELECT body, delivered_at FROM messenger_messages'));
    }

    public function testAckAndRejectAfterARelease()
    {
        foreach (['first', 'second', 'third'] as $message) {
            $this->connection->send('{"message": "'.$message.'"}', ['type' => DummyMessage::class]);
        }
        $encoded = $this->connection->get(3);
        $this->connection->release($encoded[2]['id']);

        $this->assertTrue($this->connection->ack($encoded[0]['id']));
        $this->assertTrue($this->connection->reject($encoded[1]['id']));

        $this->assertSame([['{"message": "third"}', null]], $this->driverConnection->fetchAllNumeric('SELECT body, delivered_at FROM messenger_messages'));
    }

    public function testReleaseThrowsATransportExceptionWhenTheDatabaseFails()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];
        $this->driverConnection->executeStatement('DROP TABLE messenger_messages');

        $this->expectException(TransportException::class);

        $this->connection->release($id);
    }

    public function testAWorkerThatStopsInTheMiddleOfABatchLeavesTheRestAvailable()
    {
        $transport = new DoctrineTransport($this->connection, new PhpSerializer());
        foreach (['first', 'second', 'third'] as $message) {
            $transport->send(new Envelope(new DummyMessage($message)));
        }
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        (new Worker(['doctrine' => $transport], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);

        $this->assertSame([null, null], $this->driverConnection->fetchFirstColumn('SELECT delivered_at FROM messenger_messages ORDER BY id'));
        $envelopes = (new DoctrineTransport(new Connection([], $this->driverConnection), new PhpSerializer()))->get(3);
        $this->assertSame(['second', 'third'], array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes));
    }

    public function testAWorkerThatFailsInTheMiddleOfABatchKeepsTheMessageItFailedOnHidden()
    {
        $transport = new DoctrineTransport($this->connection, new PhpSerializer());
        foreach (['first', 'second', 'third'] as $message) {
            $transport->send(new Envelope(new DummyMessage($message)));
        }
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) {
            if ('second' === $event->getEnvelope()->getMessage()->getMessage()) {
                throw new \LogicException('A listener failed.');
            }
        });

        try {
            (new Worker(['doctrine' => $transport], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);
            $this->fail('The worker should fail.');
        } catch (\LogicException) {
        }

        $rows = $this->driverConnection->fetchAllNumeric('SELECT body, delivered_at FROM messenger_messages ORDER BY id');
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('second', $rows[0][0]);
        $this->assertNotNull($rows[0][1]);
        $this->assertStringContainsString('third', $rows[1][0]);
        $this->assertNull($rows[1][1]);
        $envelopes = (new DoctrineTransport(new Connection([], $this->driverConnection), new PhpSerializer()))->get(3);
        $this->assertSame(['third'], array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes));
    }

    #[Group('time-sensitive')]
    public function testDatesAreComputedFromNow()
    {
        ClockMock::withClockMock(1000000000.5);

        $id = $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class], 2000);
        $this->connection->sendBatch([['{"message": "Hi again"}', ['type' => DummyMessage::class], 2000]]);

        $this->assertSame([
            ['2001-09-09 01:46:40', '2001-09-09 01:46:43'],
            ['2001-09-09 01:46:40', '2001-09-09 01:46:43'],
        ], $this->driverConnection->fetchAllNumeric('SELECT created_at, available_at FROM messenger_messages ORDER BY id'));
        $this->assertNull($this->connection->get());

        sleep(3);
        $this->assertEquals($id, $this->connection->get()[0]['id']);
        $this->assertSame('2001-09-09 01:46:43', $this->driverConnection->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]));

        sleep(10);
        $this->connection->keepalive($id);
        $this->assertSame('2001-09-09 01:46:53', $this->driverConnection->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]));
    }

    public function testSendWithDelay()
    {
        $this->connection->send('{"message": "Hi i am delayed"}', ['type' => DummyMessage::class], 600000);

        $qb = $this->driverConnection->createQueryBuilder()
            ->select('m.available_at')
            ->from('messenger_messages', 'm')
            ->where('m.body = :body')
            ->setParameter('body', '{"message": "Hi i am delayed"}');

        $result = $qb->executeQuery();

        $availableAt = new \DateTimeImmutable($result->fetchOne(), new \DateTimeZone('UTC'));

        $now = new \DateTimeImmutable('now + 60 seconds', new \DateTimeZone('UTC'));
        $this->assertGreaterThan($now, $availableAt);
    }

    public function testSendWithNegativeDelay()
    {
        $this->connection->send('{"message": "Hi, I am not actually delayed"}', ['type' => DummyMessage::class], -600000);

        $qb = $this->driverConnection->createQueryBuilder()
            ->select('m.available_at')
            ->from('messenger_messages', 'm')
            ->where('m.body = :body')
            ->setParameter('body', '{"message": "Hi, I am not actually delayed"}');

        $result = $qb->executeQuery();

        $availableAt = new \DateTimeImmutable($result->fetchOne(), new \DateTimeZone('UTC'));

        $now = new \DateTimeImmutable('now - 60 seconds', new \DateTimeZone('UTC'));
        $this->assertLessThan($now, $availableAt);
    }

    public function testItRetrieveTheFirstAvailableMessage()
    {
        $this->connection->setup();
        // insert messages
        // one currently handled
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi handled"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'delivered_at' => $this->formatDateTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ]);
        // one available later
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi delayed"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 13:00:00', new \DateTimeZone('UTC'))),
        ]);
        // one available
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi available"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:30:00', new \DateTimeZone('UTC'))),
        ]);

        $encoded = $this->connection->get();
        $this->assertEquals('{"message": "Hi available"}', $encoded[0]['body']);
    }

    public function testItCountMessages()
    {
        $this->connection->setup();
        // insert messages
        // one currently handled
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi handled"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'delivered_at' => $this->formatDateTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ]);
        // one available later
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi delayed"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC'))),
        ]);
        // one available
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi available"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:30:00', new \DateTimeZone('UTC'))),
        ]);
        // another available
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi available"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:30:00', new \DateTimeZone('UTC'))),
        ]);

        $this->assertSame(2, $this->connection->getMessageCount());
    }

    public function testItRetrieveTheMessageThatIsOlderThanRedeliverTimeout()
    {
        $this->connection->setup();
        $twoHoursAgo = new \DateTimeImmutable('now -2 hours', new \DateTimeZone('UTC'));
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi requeued"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'delivered_at' => $this->formatDateTime($twoHoursAgo),
        ]);
        $this->driverConnection->insert('messenger_messages', [
            'body' => '{"message": "Hi available"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
            'queue_name' => 'default',
            'created_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'))),
            'available_at' => $this->formatDateTime(new \DateTimeImmutable('2019-03-15 12:30:00', new \DateTimeZone('UTC'))),
        ]);

        $next = $this->connection->get();
        $this->assertEquals('{"message": "Hi requeued"}', $next[0]['body']);
        $this->connection->reject($next[0]['id']);
    }

    public function testFindAllInBatchesListsEachAvailableMessageOnce()
    {
        $this->connection->setup();
        $this->insertMessages(range(1, 1100), new \DateTimeImmutable('2019-03-15 12:30:00', new \DateTimeZone('UTC')));
        $this->insertMessages(range(1101, 1200), new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC')));
        $this->insertMessages([1201], new \DateTimeImmutable('2019-03-15 11:00:00', new \DateTimeZone('UTC')), new \DateTimeImmutable('now -2 hours', new \DateTimeZone('UTC')));
        $this->insertMessages([1202], new \DateTimeImmutable('2019-03-15 11:00:00', new \DateTimeZone('UTC')), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->insertMessages([1203], new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC')));
        $this->insertMessages([1204], new \DateTimeImmutable('2019-03-15 11:00:00', new \DateTimeZone('UTC')), null, 'other');
        $this->insertMessages(range(1205, 1210), new \DateTimeImmutable('2019-03-15 12:45:00', new \DateTimeZone('UTC')));

        $bodies = array_column(iterator_to_array($this->connection->findAllInBatches(), false), 'body');

        $this->assertSame(array_map(strval(...), [...range(1101, 1200), ...range(1, 1100), ...range(1205, 1210), 1201]), $bodies);
    }

    public function testFindAllInBatchesListsTheTimedOutMessagesByDeliveryDate()
    {
        $this->connection->setup();
        $availableAt = new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'));
        $this->insertMessages(range(1, 70), $availableAt, new \DateTimeImmutable('2019-03-15 13:00:03', new \DateTimeZone('UTC')));
        $this->insertMessages(range(71, 220), $availableAt, new \DateTimeImmutable('2019-03-15 13:00:01', new \DateTimeZone('UTC')));
        $this->insertMessages(range(221, 270), $availableAt, new \DateTimeImmutable('2019-03-15 13:00:02', new \DateTimeZone('UTC')));
        $this->insertMessages(range(271, 280), new \DateTimeImmutable('2019-03-15 12:00:01', new \DateTimeZone('UTC')), new \DateTimeImmutable('2019-03-15 13:00:00', new \DateTimeZone('UTC')));
        $this->insertMessages([281], new \DateTimeImmutable('2019-03-15 12:00:30', new \DateTimeZone('UTC')));

        $bodies = array_column(iterator_to_array($this->connection->findAllInBatches(), false), 'body');

        $this->assertSame(array_map(strval(...), [281, ...range(71, 220), ...range(221, 270), ...range(1, 70), ...range(271, 280)]), $bodies);
    }

    public function testFindAllInBatchesReadsTheMessagesBatchByBatch()
    {
        $this->connection->setup();
        $this->insertMessages(range(1, 1100), new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC')));

        $messages = $this->connection->findAllInBatches();
        $this->assertSame('1', $messages->current()['body']);

        $this->driverConnection->delete('messenger_messages', ['body' => '50']);
        $this->driverConnection->delete('messenger_messages', ['body' => '130']);
        $this->driverConnection->update('messenger_messages', ['delivered_at' => $this->formatDateTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))], ['body' => '1050']);
        $this->insertMessages([1101], new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC')));

        $bodies = array_column(iterator_to_array($messages, false), 'body');

        $this->assertSame(array_map(strval(...), array_values(array_diff(range(1, 1100), [130, 1050]))), $bodies);
    }

    public function testFindAllInBatchesDoesNotListTheMessagesSentDuringTheListing()
    {
        $this->connection->setup();
        $availableAt = new \DateTimeImmutable('2019-03-15 12:00:00', new \DateTimeZone('UTC'));
        $this->insertMessages(range(1, 150), $availableAt);

        $bodies = [];
        foreach ($this->connection->findAllInBatches() as $message) {
            $bodies[] = $message['body'];

            if (300 === \count($bodies)) {
                break;
            }

            $this->insertMessages([$message['body']], $availableAt);
        }

        $this->assertSame(array_map(strval(...), range(1, 150)), $bodies);
    }

    public function testTheTransportIsSetupOnGet()
    {
        $this->driverConnection->executeStatement('CREATE TABLE unrelated (unknown_type_column)');
        $this->assertFalse($this->driverConnection->createSchemaManager()->tablesExist(['messenger_messages']));
        $this->assertNull($this->connection->get());

        $this->connection->send('the body', ['my' => 'header']);
        $envelope = $this->connection->get();
        $this->assertEquals('the body', $envelope[0]['body']);
    }

    public function testSendBatch()
    {
        $statements = [];
        $connection = $this->createLoggedConnection($statements);
        $connection->setup();

        $connection->sendBatch([
            'a' => ['{"message": "a"}', ['type' => DummyMessage::class]],
            'b' => ['{"message": "b"}', ['type' => DummyMessage::class], 600000],
            'c' => ['{"message": "c"}', ['type' => DummyMessage::class], 0],
        ]);

        $this->assertCount(1, array_filter($statements, static fn (string $sql) => str_starts_with($sql, 'INSERT')));
        $this->assertSame(2, $connection->getMessageCount());
        $this->assertSame('{"message": "a"}', $connection->get()[0]['body']);
        $this->assertSame('{"message": "c"}', $connection->get()[0]['body']);
        $this->assertNull($connection->get());
    }

    public function testSendBatchSplitsLargeBatches()
    {
        $statements = [];
        $connection = $this->createLoggedConnection($statements);
        $connection->setup();

        $messages = [];
        for ($i = 0; $i < 250; ++$i) {
            $messages[] = ['{"message": "'.$i.'"}', []];
        }
        $messages[] = [str_repeat('a', 600000), []];
        $messages[] = [str_repeat('b', 600000), []];
        $connection->sendBatch($messages);

        $this->assertCount(4, array_filter($statements, static fn (string $sql) => str_starts_with($sql, 'INSERT')));
        $this->assertSame(252, $connection->getMessageCount());
    }

    public function testSendBatchSetsUpTheTable()
    {
        $this->connection->sendBatch([['{"message": "a"}', []], ['{"message": "b"}', []]]);

        $this->assertSame(2, $this->connection->getMessageCount());
    }

    public function testSendWhenTheTableIsCreatedConcurrently()
    {
        $connection = $this->createConnectionWithConcurrentSetup();

        $connection->send('the body', ['my' => 'header']);

        $this->assertSame(1, $connection->getMessageCount());
    }

    public function testGetWhenTheTableIsCreatedConcurrently()
    {
        $this->assertNull($this->createConnectionWithConcurrentSetup()->get());
    }

    public function testSendThrowsTheCreationErrorWhenTheTableCannotBeCreated()
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $driverConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $driverConnection->executeStatement('PRAGMA query_only = 1');

        $this->expectExceptionMessage('readonly database');

        (new Connection([], $driverConnection))->send('the body', []);
    }

    public function testSetupReplacesTheIndexesOfATableCreatedBeforeTheCompositeIndex()
    {
        $this->connection->setup();
        $compositeIndex = $this->listIndexNames();
        $this->assertCount(1, $compositeIndex);

        // bring the table back to the single-column indexes of older versions
        $platform = $this->driverConnection->getDatabasePlatform();
        $this->driverConnection->executeStatement($platform->getDropIndexSQL($compositeIndex[0], 'messenger_messages'));

        foreach (['queue_name', 'available_at', 'delivered_at'] as $column) {
            $this->driverConnection->executeStatement(\sprintf('CREATE INDEX idx_%s ON messenger_messages (%s)', $column, $column));
        }

        $this->assertSame(['idx_available_at', 'idx_delivered_at', 'idx_queue_name'], $this->listIndexNames());

        $this->connection->setup();

        $this->assertSame($compositeIndex, $this->listIndexNames());
    }

    private function createLoggedConnection(array &$statements): Connection
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $config->setMiddlewares([new Middleware(new class($statements) extends AbstractLogger {
            public function __construct(
                private array &$statements,
            ) {
            }

            public function log($level, $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->statements[] = $context['sql'];
                }
            }
        })]);

        $this->driverConnection = DriverManager::getConnection($this->driverConnection->getParams(), $config);

        return new Connection([], $this->driverConnection);
    }

    private function insertMessages(array $bodies, \DateTimeImmutable $availableAt, ?\DateTimeImmutable $deliveredAt = null, string $queueName = 'default'): void
    {
        foreach ($bodies as $body) {
            $this->driverConnection->insert('messenger_messages', [
                'body' => (string) $body,
                'headers' => '[]',
                'queue_name' => $queueName,
                'created_at' => $this->formatDateTime($availableAt),
                'available_at' => $this->formatDateTime($availableAt),
                'delivered_at' => $deliveredAt ? $this->formatDateTime($deliveredAt) : null,
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function listIndexNames(): array
    {
        $names = array_keys($this->driverConnection->createSchemaManager()->listTableIndexes('messenger_messages'));
        $names = array_filter($names, static fn ($name) => 'primary' !== $name);
        sort($names);

        return $names;
    }

    private function getDeliveredAt(string $id): ?string
    {
        return $this->driverConnection->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]);
    }

    private function formatDateTime(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->format($this->driverConnection->getDatabasePlatform()->getDateTimeFormatString());
    }

    private function createConnectionWithConcurrentSetup(): Connection
    {
        return new class([], $this->driverConnection) extends Connection {
            public function setup(): void
            {
                parent::setup();
                $this->driverConnection->executeStatement('CREATE TABLE messenger_messages (id INTEGER)');
            }
        };
    }
}
