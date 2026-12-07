<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Tests\History;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\History\DoctrineHistoryStore;
use Symfony\Component\Messenger\History\HistoryEntry;

#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineHistoryStoreTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $this->connection = DriverManager::getConnection((new DsnParser())->parse(getenv('MESSENGER_DOCTRINE_DSN') ?: 'pdo-sqlite://:memory:'), $config);
        $this->connection->executeStatement('DROP TABLE IF EXISTS messenger_history');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS messenger_history');
        $this->connection->close();
    }

    public function testAnEntryIsStoredAndFound()
    {
        $store = $this->createStore();
        $store->add(new HistoryEntry('App\Message\ShipOrder', 'orders', new \DateTimeImmutable('2026-12-07 11:00:00', new \DateTimeZone('Europe/Berlin')), 42, 2, 'RuntimeException: The order does not exist.', ['body' => '{"id":1}', 'headers' => ['type' => 'App\Message\ShipOrder']]));

        $id = (string) $this->connection->fetchOne('SELECT id FROM messenger_history');
        $entry = $store->find($id);

        $this->assertSame($id, $entry->id);
        $this->assertSame('App\Message\ShipOrder', $entry->messageClass);
        $this->assertSame('orders', $entry->transportName);
        $this->assertSame('2026-12-07 10:00:00 UTC', $entry->handledAt->format('Y-m-d H:i:s T'));
        $this->assertSame(42, $entry->duration);
        $this->assertSame(2, $entry->retryCount);
        $this->assertSame('RuntimeException: The order does not exist.', $entry->error);
        $this->assertSame(['body' => '{"id":1}', 'headers' => ['type' => 'App\Message\ShipOrder']], $entry->encodedEnvelope);
    }

    public function testAnEntryWithoutContentNorHeadersIsStored()
    {
        $store = $this->createStore();
        $store->add($this->createEntry('App\Message\ShipOrder'));
        $store->add(new HistoryEntry('App\Message\ShipOrder', 'orders', new \DateTimeImmutable(), 42, 0, null, ['body' => 'O:8:"stdClass":0:{}']));

        [$withBody, $withoutContent] = [...$store->all()];

        $this->assertNull($withoutContent->error);
        $this->assertNull($withoutContent->encodedEnvelope);
        $this->assertSame(['body' => 'O:8:"stdClass":0:{}'], $withBody->encodedEnvelope);
    }

    public function testTheLatestEntriesComeFirst()
    {
        $store = $this->createStore();
        $store->add($this->createEntry('App\Message\ShipOrder'));
        $store->add($this->createEntry('App\Message\SendInvoice'));
        $store->add($this->createEntry('App\Message\ShipOrder', 'failed'));

        $this->assertSame(['failed', 'invoices', 'orders'], array_map(static fn (HistoryEntry $entry) => $entry->transportName, [...$store->all()]));
        $this->assertSame(['failed', 'invoices'], array_map(static fn (HistoryEntry $entry) => $entry->transportName, [...$store->all(2)]));
        $this->assertSame(['failed', 'orders'], array_map(static fn (HistoryEntry $entry) => $entry->transportName, [...$store->all(50, 'App\Message\ShipOrder')]));
    }

    public function testAnUnknownEntryIsNotFound()
    {
        $store = $this->createStore();

        $this->assertNull($store->find('1'), 'The table does not exist yet.');
        $this->assertSame([], [...$store->all()]);

        $store->add($this->createEntry('App\Message\ShipOrder'));

        $this->assertNull($store->find('404'));
        $this->assertNull($store->find('not-an-id'));
    }

    public function testTheExpiredEntriesAreRemoved()
    {
        $store = new DoctrineHistoryStore($this->connection, 'messenger_history', 3600, 1.0);
        $now = new \DateTimeImmutable();

        $store->add(new HistoryEntry('App\Message\ShipOrder', 'expired', $now->modify('-2 hours'), 42));
        $store->add(new HistoryEntry('App\Message\ShipOrder', 'kept', $now->modify('-30 minutes'), 42));
        $store->add(new HistoryEntry('App\Message\ShipOrder', 'latest', $now, 42));

        $this->assertSame(['latest', 'kept'], array_map(static fn (HistoryEntry $entry) => $entry->transportName, [...$store->all()]));
    }

    public function testTheTableIsNotCreatedInsideATransaction()
    {
        $store = $this->createStore();

        $this->connection->beginTransaction();

        try {
            $store->add($this->createEntry('App\Message\ShipOrder'));
            $this->fail('The entry must not be added.');
        } catch (TableNotFoundException) {
            $this->assertFalse($this->connection->createSchemaManager()->tablesExist(['messenger_history']));
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testSetupIsIdempotent()
    {
        $store = $this->createStore();
        $store->setup();
        $store->setup();

        $this->assertTrue($this->connection->createSchemaManager()->tablesExist(['messenger_history']));
    }

    public function testConfigureSchemaAddsTheTableOnce()
    {
        $store = $this->createStore();

        $schema = $store->configureSchema(new Schema(), $this->connection, static fn (): bool => true);
        $this->assertTrue($schema->hasTable('messenger_history'));

        $schema = $store->configureSchema($schema, $this->connection, static fn (): bool => true);
        $this->assertCount(1, $schema->getTables());
    }

    public function testConfigureSchemaSkipsAConnectionToAnotherDatabase()
    {
        $otherConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $schema = $this->createStore()->configureSchema(new Schema(), $otherConnection, static fn (): bool => false);

        $this->assertFalse($schema->hasTable('messenger_history'));
    }

    private function createStore(): DoctrineHistoryStore
    {
        return new DoctrineHistoryStore($this->connection, 'messenger_history', 2592000, 0.0);
    }

    private function createEntry(string $messageClass, ?string $transportName = null): HistoryEntry
    {
        return new HistoryEntry($messageClass, $transportName ?? ('App\Message\ShipOrder' === $messageClass ? 'orders' : 'invoices'), new \DateTimeImmutable(), 42);
    }
}
