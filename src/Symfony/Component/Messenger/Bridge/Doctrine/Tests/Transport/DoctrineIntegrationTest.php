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
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Exception\TransportException;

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

    public function testConnectionSendAndGet()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $encoded = $this->connection->get();
        $this->assertEquals('{"message": "Hi"}', $encoded['body']);
        $this->assertEquals(['type' => DummyMessage::class], $encoded['headers']);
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
    #[TestWith(['ack'])]
    #[TestWith(['reject'])]
    public function testLateAckOrRejectDeletesTheRedeliveredMessage(string $method)
    {
        $other = new Connection(['redeliver_timeout' => 10], $this->driverConnection);
        $id = $this->connection->send('first', []);
        $this->assertSame($id, (string) $this->connection->get()['id']);

        sleep(11);
        $this->assertSame($id, (string) $other->get()['id']);
        $this->assertTrue($this->connection->$method($id));
        $this->assertNull($other->find($id));
    }

    #[Group('time-sensitive')]
    public function testLateKeepaliveDoesNotExtendAnotherWorkersDelivery()
    {
        $other = new Connection(['redeliver_timeout' => 10], $this->driverConnection);
        $id = $this->connection->send('first', []);
        $this->assertSame($id, (string) $this->connection->get()['id']);

        sleep(11);
        $this->assertSame($id, (string) $other->get()['id']);

        sleep(5);
        $this->connection->keepalive($id);
        sleep(6);
        $this->assertSame($id, (string) $other->get()['id']);
    }

    public function testKeepaliveCanClaimAMessageSelectedById()
    {
        $id = $this->connection->send('failed', []);
        $this->assertNotNull($this->connection->find($id));
        $this->connection->keepalive($id);

        $this->assertNull($this->connection->get());
        $this->assertTrue($this->connection->ack($id));
    }

    #[Group('time-sensitive')]
    public function testKeepaliveRenewsTheLease()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $encoded = $this->connection->get();
        $before = $this->getDeliveredAt($encoded['id']);

        sleep(1);
        $this->connection->keepalive($encoded['id']);
        $renewed = $this->getDeliveredAt($encoded['id']);
        $this->assertGreaterThan($before, $renewed);

        sleep(1);
        $this->connection->keepalive($encoded['id']);
        $this->assertGreaterThan($renewed, $this->getDeliveredAt($encoded['id']));
    }

    #[Group('time-sensitive')]
    public function testKeepaliveWhileTheConnectionIsInATransaction()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $encoded = $this->connection->get();
        $before = $this->getDeliveredAt($encoded['id']);

        sleep(1);
        $this->driverConnection->beginTransaction();
        $this->connection->keepalive($encoded['id']);
        $this->driverConnection->commit();

        $this->assertGreaterThan($before, $this->getDeliveredAt($encoded['id']));
    }

    public function testSendWithDelay()
    {
        $this->connection->send('{"message": "Hi i am delayed"}', ['type' => DummyMessage::class], 600000);

        $qb = $this->driverConnection->createQueryBuilder()
            ->select('m.available_at')
            ->from('messenger_messages', 'm')
            ->where('m.body = :body')
            ->setParameter('body', '{"message": "Hi i am delayed"}');

        // DBAL 2 compatibility
        $result = method_exists($qb, 'executeQuery') ? $qb->executeQuery() : $qb->execute();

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

        // DBAL 2 compatibility
        $result = method_exists($qb, 'executeQuery') ? $qb->executeQuery() : $qb->execute();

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
        $this->assertEquals('{"message": "Hi available"}', $encoded['body']);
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
        $this->assertEquals('{"message": "Hi requeued"}', $next['body']);
        $this->connection->reject($next['id']);
    }

    public function testTheTransportIsSetupOnGet()
    {
        $this->driverConnection->executeStatement('CREATE TABLE unrelated (unknown_type_column)');
        $this->assertFalse($this->driverConnection->createSchemaManager()->tablesExist(['messenger_messages']));
        $this->assertNull($this->connection->get());

        $this->connection->send('the body', ['my' => 'header']);
        $envelope = $this->connection->get();
        $this->assertEquals('the body', $envelope['body']);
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
