<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\OneTimeTask\Store;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\DoctrineDbalStore;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineDbalStoreTest extends OneTimeTaskStoreTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::createConnection();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testTheTableIsCreatedWhenATaskIsCreated()
    {
        $store = new DoctrineDbalStore($this->connection);

        $this->assertFalse($this->connection->createSchemaManager()->tablesExist(['scheduler_one_time_tasks']));
        $this->assertTrue($store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable()));
        $this->assertTrue($this->connection->createSchemaManager()->tablesExist(['scheduler_one_time_tasks']));
        $this->assertSame(OneTimeTaskState::Dispatched, $store->get('2026-12-a')->state);
    }

    public function testReadingDoesNotCreateTheTable()
    {
        $store = new DoctrineDbalStore($this->connection);

        $this->assertNull($store->get('2026-12-a'));
        $this->assertSame([], $store->all());
        $store->transition('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());
        $store->forget('2026-12-a');

        $this->assertFalse($this->connection->createSchemaManager()->tablesExist(['scheduler_one_time_tasks']));
    }

    public function testTheTableIsNotCreatedInsideATransaction()
    {
        $store = new DoctrineDbalStore($this->connection);

        $this->connection->beginTransaction();

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('The "scheduler_one_time_tasks" table does not exist and cannot be created inside a transaction');

            $store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable());
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testATaskIsCreatedOnceInsideATransaction()
    {
        $store = new DoctrineDbalStore($this->connection);
        $store->setup();

        $this->connection->beginTransaction();
        $this->assertTrue($store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable()));
        $this->assertFalse($store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable()));
        $this->connection->commit();

        $this->assertSame(OneTimeTaskState::Dispatched, $store->get('2026-12-a')->state);
    }

    public function testSetupCanBeCalledSeveralTimes()
    {
        $store = new DoctrineDbalStore($this->connection, 'app_one_time_tasks');

        $store->setup();
        $store->setup();

        $this->assertTrue($this->connection->createSchemaManager()->tablesExist(['app_one_time_tasks']));
        $this->assertTrue($store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable()));
    }

    public function testDatesAreStoredInUtc()
    {
        $store = new DoctrineDbalStore($this->connection);

        $store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('Europe/Berlin')));

        $this->assertSame('2026-12-06 02:12:44', $this->connection->fetchOne('SELECT created_at FROM scheduler_one_time_tasks'));
        $this->assertSame('UTC', $store->get('2026-12-a')->createdAt->getTimezone()->getName());
    }

    public function testConfigureSchemaAddsTheTableOnce()
    {
        $store = new DoctrineDbalStore($this->connection);

        $schema = $store->configureSchema(new Schema(), $this->connection, static fn (): bool => false);
        $this->assertTrue($schema->hasTable('scheduler_one_time_tasks'));

        $table = $schema->getTable('scheduler_one_time_tasks');
        $this->assertTrue($table->hasColumn('id'));
        $this->assertTrue($table->hasColumn('state'));
        $this->assertTrue($table->hasColumn('created_at'));
        $this->assertTrue($table->hasColumn('updated_at'));
        $this->assertTrue($table->hasColumn('error'));

        $this->assertSame($schema, $store->configureSchema($schema, $this->connection, static fn (): bool => false));
    }

    public function testConfigureSchemaSkipsAConnectionToAnotherDatabase()
    {
        $store = new DoctrineDbalStore($this->connection);
        $otherConnection = self::createConnection();

        $schema = $store->configureSchema(new Schema(), $otherConnection, static fn (): bool => false);

        $this->assertFalse($schema->hasTable('scheduler_one_time_tasks'));

        $otherConnection->close();
    }

    protected function createStore(): OneTimeTaskStoreInterface
    {
        return new DoctrineDbalStore($this->connection);
    }

    private static function createConnection(): Connection
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    }
}
