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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\PostgreSqlStore;
use Symfony\Component\Lock\Test\AbstractStoreTestCase;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
#[RequiresPhpExtension('pdo_pgsql')]
#[Group('integration')]
class PostgreSqlStoreTest extends AbstractStoreTestCase
{
    use BlockingStoreTestTrait;
    use SharedLockStoreTestTrait;

    public function getPostgresHost(): string
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        return $host;
    }

    public function getStore(): PersistingStoreInterface
    {
        $host = $this->getPostgresHost();

        return new PostgreSqlStore('pgsql:host='.$host, ['db_username' => 'postgres', 'db_password' => 'password']);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testInvalidDriver()
    {
        $store = new PostgreSqlStore('sqlite:/tmp/foo.db');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The adapter "Symfony\Component\Lock\Store\PostgreSqlStore" does not support');
        $store->exists(new Key('foo'));
    }

    #[Group('time-sensitive')]
    public function testReconnectsAfterTheServerEndedTheConnection()
    {
        $dsn = 'pgsql:host='.$this->getPostgresHost().';user=postgres;password=password';
        $store = new PostgreSqlStore($dsn.';application_name=sf_postgresql_store');
        $store->save($lost = new Key(__METHOD__));
        $this->assertTrue((new \PDO($dsn))->query("SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE application_name = 'sf_postgresql_store'")->fetchColumn());
        sleep(1);

        try {
            $store->save(new Key('other'));
            $this->fail('Losing the locks of the session should be reported.');
        } catch (\PDOException) {
        }

        $this->assertFalse($store->exists($lost));
        $store->save($key = new Key(__METHOD__));
        $this->assertTrue($store->exists($key));
    }

    #[Group('time-sensitive')]
    public function testCloseAfterTheServerEndedTheConnection()
    {
        $dsn = 'pgsql:host='.$this->getPostgresHost().';user=postgres;password=password';
        $store = new PostgreSqlStore($dsn.';application_name=sf_postgresql_store_close');
        $store->save($key = new Key(__METHOD__));
        $store->delete($key);
        $this->assertTrue((new \PDO($dsn))->query("SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE application_name = 'sf_postgresql_store_close'")->fetchColumn());
        sleep(1);

        $store->close();

        $store->save($key);
        $this->assertTrue($store->exists($key));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['save'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['saveRead'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['waitAndSave'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['waitAndSaveRead'])]
    public function testRepeatedAcquisitionWithStringifiedFetches(string $method)
    {
        $conn = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password', [\PDO::ATTR_STRINGIFY_FETCHES => true]);
        $store = new PostgreSqlStore($conn);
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
        $conn = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $store = new PostgreSqlStore($conn);
        $key = new Key(__METHOD__);
        $conn->beginTransaction();
        try {
            $conn->exec('SELECT pg_advisory_xact_lock'.($shared ? '_shared' : '').'('.crc32((string) $key).')');
            $shared ? $store->saveRead($key) : $store->save($key);
            $store->delete($key);
            $this->assertFalse($store->exists($key));
        } finally {
            $conn->rollBack();
        }
    }

    public function testDifferentAdvisoryKeyWithSameLowBitsDoesNotKeepLockAlive()
    {
        $conn = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $store = new PostgreSqlStore($conn);
        $key = new Key(__METHOD__);
        $store->save($key);

        $conn->exec('SELECT pg_advisory_unlock_all()');
        $conn->exec('SELECT pg_advisory_lock(4294967296 + '.crc32((string) $key).')');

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

    public function testWaitAndSaveOnANewConnectionAfterTheOldOneIsFreed()
    {
        $pdo = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        (new PostgreSqlStore($pdo))->save(new Key(__METHOD__));
        $pdo = null;

        // PHP reuses the object id of the freed connection for the new one
        $pdo = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('SET lock_timeout = 5000');
        $store = new PostgreSqlStore($pdo);

        $key = new Key(__METHOD__);
        // the server can still be ending the old session
        $store->waitAndSave($key);
        $this->assertTrue($store->exists($key));

        $store->delete($key);
    }

    public function testWaitAndSaveAfterConflictReleasesLockFromInternalStore()
    {
        $store1 = $this->getStore();
        $postgresHost = $this->getPostgresHost();
        $pdo = new \PDO('pgsql:host='.$postgresHost, 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store2 = new PostgreSqlStore($pdo);

        $store1Key = new Key(__METHOD__);

        $store1->save($store1Key);

        // set a low time out then try to wait and save, which will fail
        // because the key is already set above.
        $pdo->exec('SET statement_timeout = 1');
        $waitSaveError = null;
        try {
            $store2->waitAndSave(new Key(__METHOD__));
        } catch (\PDOException $waitSaveError) {
        }
        $this->assertInstanceOf(\PDOException::class, $waitSaveError, 'waitAndSave should have thrown');
        $pdo->exec('SET statement_timeout = 0');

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
        $postgresHost = $this->getPostgresHost();
        $pdo = new \PDO('pgsql:host='.$postgresHost, 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store2 = new PostgreSqlStore($pdo);

        $store1Key = new Key(__METHOD__);

        $store1->save($store1Key);

        // set a low time out then try to wait and save, which will fail
        // because the key is already set above.
        $pdo->exec('SET statement_timeout = 1');
        $waitSaveError = null;
        try {
            $store2->waitAndSaveRead(new Key(__METHOD__));
        } catch (\PDOException $waitSaveError) {
        }
        $this->assertInstanceOf(\PDOException::class, $waitSaveError, 'waitAndSave should have thrown');

        $store1->delete($store1Key);
        $this->assertFalse($store1->exists($store1Key));

        $store2Key = new Key(__METHOD__);
        // since the lock is going to be acquired in read mode and is not exclusive
        // this won't every throw a LockConflictedException as it would from
        // waitAndSave, but it will hang indefinitely as it waits for postgres
        // so set a time out of 2 seconds here so the test doesn't just sit forever
        $pdo->exec('SET statement_timeout = 20000');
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
        $pdo = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store1 = new PostgreSqlStore($pdo);
        $store2 = $this->getStore();

        $resource = __METHOD__;
        $key1 = new Key($resource);
        $key2 = new Key($resource);

        $store1->saveRead($key1);
        $store2->saveRead($key2);

        $pdo->exec('SET statement_timeout = 1');
        try {
            $store1->waitAndSave($key1);
            $this->fail('The store shouldn\'t promote a read lock shared with another connection');
        } catch (\PDOException) {
        }
        $pdo->exec('SET statement_timeout = 0');

        $this->assertTrue($store1->exists($key1));

        $store1->delete($key1);
        $store2->save($key2);
        $this->assertTrue($store2->exists($key2));
    }

    #[RequiresPhpExtension('pgsql')]
    public function testFailedDemotionKeepsTheWriteLock()
    {
        $pdo = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store = new PostgreSqlStore($pdo);

        $key = new Key(__METHOD__);
        $store->save($key);

        $waiter = pg_connect('host='.$this->getPostgresHost().' user=postgres password=password', \PGSQL_CONNECT_FORCE_NEW);
        pg_query($waiter, 'SET lock_timeout = 5000');
        pg_send_query($waiter, 'SELECT pg_advisory_lock('.crc32((string) $key).')');
        while (pg_connection_busy($waiter) && !$pdo->query('SELECT count(*) FROM pg_locks WHERE NOT granted AND pid = '.pg_get_pid($waiter))->fetchColumn()) {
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
        $store = $this->getStore();
        $key = new Key(__METHOD__);
        $this->assertFalse($store->exists($key));
        $conn = \WeakReference::create((new \ReflectionProperty($store, 'conn'))->getValue($store));

        $store->close();
        $this->assertNull($conn->get());

        $store->save($key);
        $this->assertTrue($store->exists($key));
        $store->delete($key);
    }

    public function testCloseKeepsTheConnectionWhileALockIsHeld()
    {
        $store = $this->getStore();
        $key = new Key(__METHOD__);
        $store->save($key);
        $conn = \WeakReference::create((new \ReflectionProperty($store, 'conn'))->getValue($store));

        $store->close();
        $this->assertNotNull($conn->get());
        $this->assertTrue($store->exists($key));

        $store->delete($key);
        $store->close();
        $this->assertNull($conn->get());
    }

    public function testCloseKeepsAnInjectedConnection()
    {
        $pdo = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store = new PostgreSqlStore($pdo);

        $store->close();

        $this->assertSame($pdo, (new \ReflectionProperty($store, 'conn'))->getValue($store));
    }

    public function testSaveAfterTheSessionLostTheLock()
    {
        $pdo = new \PDO('pgsql:host='.$this->getPostgresHost(), 'postgres', 'password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store = new PostgreSqlStore($pdo);

        $key1 = new Key(__METHOD__);
        $store->save($key1);

        $pdo->exec('SELECT pg_advisory_unlock_all()');
        $this->assertFalse($store->exists($key1));

        $key2 = new Key(__METHOD__);
        $store->save($key2);

        $this->assertTrue($store->exists($key2));

        $store->delete($key2);
        $this->assertFalse($store->exists($key2));
    }
}
