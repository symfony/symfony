<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Tests\Store;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;
use Symfony\Component\Lock\Test\AbstractStoreTestCase;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
#[RequiresPhpExtension('pdo_pgsql')]
#[Group('integration')]
class DoctrineDbalPostgreSqlStoreTest extends AbstractStoreTestCase
{
    use BlockingStoreTestTrait;
    use SharedLockStoreTestTrait;

    public function createPostgreSqlConnection(): Connection
    {
        if (!getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        return self::getDbalConnection('pdo-pgsql://postgres:password@'.getenv('POSTGRES_HOST'));
    }

    public function getStore(): PersistingStoreInterface
    {
        $conn = $this->createPostgreSqlConnection();

        return new DoctrineDbalPostgreSqlStore($conn);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    #[DataProvider('getInvalidDrivers')]
    public function testInvalidDriver($connOrDsn)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The adapter "Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore" does not support');

        $store = new DoctrineDbalPostgreSqlStore($connOrDsn);
        $store->exists(new Key('foo'));
    }

    public static function getInvalidDrivers()
    {
        yield ['sqlite:///tmp/foo.db'];
        yield [self::getDbalConnection('sqlite:///tmp/foo.db')];
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['save'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['saveRead'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['waitAndSave'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['waitAndSaveRead'])]
    public function testRepeatedAcquisitionWithStringifiedFetches(string $method)
    {
        $conn = $this->createPostgreSqlConnection();
        $conn->getNativeConnection()->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $store = new DoctrineDbalPostgreSqlStore($conn);
        $key = new Key(__METHOD__.$method);

        $store->$method($key);
        $store->$method($key);
        $this->assertTrue($store->exists($key));

        $store->delete($key);

        $other = $this->getStore();
        $other->save($key);
        $this->assertTrue($other->exists($key));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testDeleteLeavesTransactionLockOnTheSameKey(bool $shared)
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);
        $key = new Key(__METHOD__);
        $conn->beginTransaction();
        try {
            $conn->executeStatement('SELECT pg_advisory_xact_lock'.($shared ? '_shared' : '').'('.crc32((string) $key).')');
            $shared ? $store->saveRead($key) : $store->save($key);
            $store->delete($key);
            $this->assertFalse($store->exists($key));
        } finally {
            $conn->rollBack();
        }
    }

    public function testDifferentAdvisoryKeyWithSameLowBitsDoesNotKeepLockAlive()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);
        $key = new Key(__METHOD__);
        $store->save($key);

        $conn->executeStatement('SELECT pg_advisory_unlock_all()');
        $conn->executeStatement('SELECT pg_advisory_lock(4294967296 + '.crc32((string) $key).')');

        $this->assertFalse($store->exists($key));
    }

    public function testSaveAfterConflict()
    {
        $store1 = $this->getStore();
        $store2 = $this->getStore();

        $key = new Key(__METHOD__);

        $store1->save($key);
        $this->assertTrue($store1->exists($key));

        $lockConflicted = false;
        try {
            $store2->save($key);
        } catch (LockConflictedException $lockConflictedException) {
            $lockConflicted = true;
        }

        $this->assertTrue($lockConflicted);
        $this->assertFalse($store2->exists($key));

        $store1->delete($key);

        $store2->save($key);
        $this->assertTrue($store2->exists($key));
    }

    public function testLockIsHeldOnThePrimaryServer()
    {
        $primary = $this->createPostgreSqlConnection();
        $conn = DriverManager::getConnection([
            'wrapperClass' => PrimaryReadReplicaConnection::class,
            'driver' => 'pdo_pgsql',
            'primary' => $primary->getParams(),
            'replica' => [$primary->getParams()],
        ], $primary->getConfiguration());
        $store = new DoctrineDbalPostgreSqlStore($conn);

        $key = new Key(__METHOD__);
        $store->save($key);
        $this->assertTrue($conn->isConnectedToPrimary());

        $conn->executeStatement('SELECT 1');
        $this->assertTrue($store->exists($key));

        $store->delete($key);
        $this->assertFalse($store->exists($key));
    }

    public function testInternalStoreIsFreedWithTheConnection()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);
        $store->save(new Key(__METHOD__));

        $internalStore = \WeakReference::create((fn () => $this->getInternalStore())->call($store));
        unset($store, $conn);

        $this->assertNull($internalStore->get());
    }

    public function testWaitAndSaveAfterConflictReleasesLockFromInternalStore()
    {
        $store1 = $this->getStore();
        $conn = $this->createPostgreSqlConnection();
        $store2 = new DoctrineDbalPostgreSqlStore($conn);

        $store1Key = new Key(__METHOD__);

        $store1->save($store1Key);

        // set a low time out then try to wait and save, which will fail
        // because the key is already set above.
        $conn->executeStatement('SET statement_timeout = 1');
        $waitSaveError = null;
        try {
            $store2->waitAndSave(new Key(__METHOD__));
        } catch (DBALException $waitSaveError) {
        }
        $this->assertInstanceOf(DBALException::class, $waitSaveError, 'waitAndSave should have thrown');
        $conn->executeStatement('SET statement_timeout = 0');

        $store1->delete($store1Key);
        $this->assertFalse($store1->exists($store1Key));

        $store2Key = new Key(__METHOD__);
        $lockConflicted = false;
        try {
            $store2->waitAndSave($store2Key);
        } catch (LockConflictedException $lockConflictedException) {
            $lockConflicted = true;
        }

        $this->assertFalse($lockConflicted, 'lock should be available now that its been remove from $store1');
        $this->assertTrue($store2->exists($store2Key));
    }

    public function testWaitAndSaveReadAfterConflictReleasesLockFromInternalStore()
    {
        $store1 = $this->getStore();
        $conn = $this->createPostgreSqlConnection();
        $store2 = new DoctrineDbalPostgreSqlStore($conn);

        $store1Key = new Key(__METHOD__);

        $store1->save($store1Key);

        // set a low time out then try to wait and save, which will fail
        // because the key is already set above.
        $conn->executeStatement('SET statement_timeout = 1');
        $waitSaveError = null;
        try {
            $store2->waitAndSaveRead(new Key(__METHOD__));
        } catch (DBALException $waitSaveError) {
        }
        $this->assertInstanceOf(DBALException::class, $waitSaveError, 'waitAndSaveRead should have thrown');

        $store1->delete($store1Key);
        $this->assertFalse($store1->exists($store1Key));

        $store2Key = new Key(__METHOD__);
        // since the lock is going to be acquired in read mode and is not exclusive
        // this won't every throw a LockConflictedException as it would from
        // waitAndSave, but it will hang indefinitely as it waits for postgres
        // so set a time out of 2 seconds here so the test doesn't just sit forever
        $conn->executeStatement('SET statement_timeout = 2000');
        $store2->waitAndSaveRead($store2Key);

        $this->assertTrue($store2->exists($store2Key));
    }

    public function testFailedPromotionKeepsTheReadLock()
    {
        $store1 = $this->getStore();
        $store2 = $this->getStore();

        $resource = __METHOD__;
        $key1 = new Key($resource);
        $key2 = new Key($resource);

        $store1->saveRead($key1);
        $store2->saveRead($key2);

        try {
            $store1->save($key1);
            $this->fail('The store shouldn\'t promote a read lock shared with another connection');
        } catch (LockConflictedException) {
        }

        $this->assertTrue($store1->exists($key1));

        $store1->delete($key1);
        $store2->save($key2);
        $this->assertTrue($store2->exists($key2));
    }

    public function testFailedBlockingPromotionKeepsTheReadLock()
    {
        $conn = $this->createPostgreSqlConnection();
        $store1 = new DoctrineDbalPostgreSqlStore($conn);
        $store2 = $this->getStore();

        $resource = __METHOD__;
        $key1 = new Key($resource);
        $key2 = new Key($resource);

        $store1->saveRead($key1);
        $store2->saveRead($key2);

        $conn->executeStatement('SET statement_timeout = 1');
        try {
            $store1->waitAndSave($key1);
            $this->fail('The store shouldn\'t promote a read lock shared with another connection');
        } catch (DBALException) {
        }
        $conn->executeStatement('SET statement_timeout = 0');

        $this->assertTrue($store1->exists($key1));

        $store1->delete($key1);
        $store2->save($key2);
        $this->assertTrue($store2->exists($key2));
    }

    #[RequiresPhpExtension('pgsql')]
    public function testFailedDemotionKeepsTheWriteLock()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);

        $key = new Key(__METHOD__);
        $store->save($key);

        $waiter = pg_connect('host='.getenv('POSTGRES_HOST').' user=postgres password=password', \PGSQL_CONNECT_FORCE_NEW);
        pg_query($waiter, 'SET lock_timeout = 5000');
        pg_send_query($waiter, 'SELECT pg_advisory_lock('.crc32((string) $key).')');
        while (pg_connection_busy($waiter) && !$conn->fetchOne('SELECT count(*) FROM pg_locks WHERE NOT granted AND pid = '.pg_get_pid($waiter))) {
            usleep(10000);
        }

        try {
            $store->saveRead($key);
            $this->fail('The store shouldn\'t demote a write lock while another connection waits for it');
        } catch (LockConflictedException) {
        }

        $this->assertTrue($store->exists($key));

        $store->delete($key);
        $this->assertSame(\PGSQL_TUPLES_OK, pg_result_status(pg_get_result($waiter)));
        pg_close($waiter);
    }

    public function testCloseClosesTheConnection()
    {
        $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore('pgsql+advisory://postgres:password@'.getenv('POSTGRES_HOST'));
        $conn = (new \ReflectionProperty($store, 'conn'))->getValue($store);
        $key = new Key(__METHOD__);
        $this->assertFalse($store->exists($key));
        $this->assertTrue($conn->isConnected());

        $store->close();
        $this->assertFalse($conn->isConnected());

        $store->save($key);
        $this->assertTrue($store->exists($key));
        $store->delete($key);
    }

    public function testCloseKeepsTheConnectionWhileALockIsHeld()
    {
        $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore('pgsql+advisory://postgres:password@'.getenv('POSTGRES_HOST'));
        $conn = (new \ReflectionProperty($store, 'conn'))->getValue($store);
        $key = new Key(__METHOD__);
        $store->save($key);

        $store->close();
        $this->assertTrue($conn->isConnected());
        $this->assertTrue($store->exists($key));

        $store->delete($key);
        $store->close();
        $this->assertFalse($conn->isConnected());
    }

    public function testCloseKeepsAnInjectedConnection()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);
        $this->assertFalse($store->exists(new Key(__METHOD__)));

        $store->close();

        $this->assertTrue($conn->isConnected());
    }

    public function testSaveAfterTheSessionIsLost()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);

        $key1 = new Key(__METHOD__);
        $store->save($key1);

        $conn->close();
        $store->delete($key1);

        $key2 = new Key(__METHOD__);
        $store->save($key2);

        $this->assertTrue($store->exists($key2));
        $this->assertFalse($store->exists($key1));

        $store->delete($key2);
        $this->assertFalse($store->exists($key2));
    }

    public function testSaveAfterTheSessionIsLostWithAReadLock()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);

        $key1 = new Key(__METHOD__);
        $store->saveRead($key1);

        $conn->close();
        $store->delete($key1);

        $key2 = new Key(__METHOD__);
        $store->save($key2);

        $this->assertTrue($store->exists($key2));
        $this->assertFalse($store->exists($key1));

        $store->delete($key2);
        $this->assertFalse($store->exists($key2));
    }

    public function testSaveAfterTheSessionIsLostWithoutDelete()
    {
        $conn = $this->createPostgreSqlConnection();
        $store = new DoctrineDbalPostgreSqlStore($conn);

        $key1 = new Key(__METHOD__);
        $store->save($key1);

        $conn->close();
        $this->assertFalse($store->exists($key1));

        $key2 = new Key(__METHOD__);
        $store->save($key2);

        $this->assertTrue($store->exists($key2));

        $store->delete($key2);
        $this->assertFalse($store->exists($key2));
    }

    private static function getDbalConnection(string $dsn): Connection
    {
        $params = (new DsnParser(['sqlite' => 'pdo_sqlite']))->parse($dsn);
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        return DriverManager::getConnection($params, $config);
    }
}
