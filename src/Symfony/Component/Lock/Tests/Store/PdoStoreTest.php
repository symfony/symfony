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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Lock\Test\AbstractStoreTestCase;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
#[RequiresPhpExtension('pdo_sqlite')]
class PdoStoreTest extends AbstractStoreTestCase
{
    use ExpiringStoreTestTrait;
    use FreshKeyTestTrait;
    use MysqlDaylightSavingTimeTestTrait;

    protected static string $dbFile;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_lock');

        $store = new PdoStore('sqlite:'.self::$dbFile);
        $store->createTable();
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dbFile);
    }

    protected function getClockDelay(): int
    {
        return 1000000;
    }

    public function testRefreshDoesNotTakeOverTheExpiredLockOfAnotherOwner()
    {
        $connection = new \PDO('sqlite::memory:');
        $store = new PdoStore($connection);
        $key = new Key(__METHOD__);
        $other = new Key(__METHOD__);
        $store->save($key);
        $connection->exec('UPDATE lock_keys SET key_expiration = 0');
        $store->save($other);
        $connection->exec('UPDATE lock_keys SET key_expiration = 0');

        $this->expectException(LockConflictedException::class);
        $store->putOffExpiration($key, 30);
    }

    public function testRefreshAnExpiredLockThatNobodyElseAcquired()
    {
        $connection = new \PDO('sqlite::memory:');
        $store = new PdoStore($connection);
        $key = new Key(__METHOD__);
        $store->save($key);
        $connection->exec('UPDATE lock_keys SET key_expiration = 0');
        $this->assertFalse($store->exists($key));

        $store->putOffExpiration($key, 30);

        $this->assertTrue($store->exists($key));
    }

    public function getStore(): PersistingStoreInterface
    {
        $pdo = new \PDO('sqlite:'.self::$dbFile);
        // On a busy disk, the flushes and the journal file can take longer than the TTL of the locks
        $pdo->exec('PRAGMA synchronous = OFF');
        $pdo->exec('PRAGMA journal_mode = MEMORY');

        return new PdoStore($pdo);
    }

    protected function createMysqlStore(array $params): array
    {
        $pdo = new \PDO('mysql:host='.$params['host'].';dbname='.$params['dbname'], $params['user'], $params['password']);

        return [new PdoStore($pdo, [], 0.0), $pdo->exec(...)];
    }

    public function testAbortAfterExpiration()
    {
        $this->markTestSkipped('Pdo expects a TTL greater than 1 sec. Simulating a slow network is too hard');
    }

    public function testInvalidTtl()
    {
        $this->expectException(InvalidTtlException::class);
        $store = $this->getStore();
        $store->putOffExpiration(new Key('toto'), 0.1);
    }

    public function testInvalidTtlConstruct()
    {
        $this->expectException(InvalidTtlException::class);

        return new PdoStore('sqlite:'.self::$dbFile, [], 0.1, 0);
    }

    #[DataProvider('provideDsnWithSQLite')]
    public function testDsnWithSQLite(string $dsn, ?string $file = null)
    {
        $key = new Key(__METHOD__);

        try {
            $store = new PdoStore($dsn);

            $store->save($key);
            $this->assertTrue($store->exists($key));
        } finally {
            if (null !== $file) {
                @unlink($file);
            }
        }
    }

    public static function provideDsnWithSQLite()
    {
        $dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_cache');
        yield 'SQLite file' => ['sqlite:'.$dbFile.'2', $dbFile.'2'];
        yield 'SQLite in memory' => ['sqlite::memory:'];
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testDsnWithPostgreSQL()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $key = new Key(__METHOD__);

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';

        try {
            $store = new PdoStore($dsn);

            $store->save($key);
            $this->assertTrue($store->exists($key));
        } finally {
            $pdo = new \PDO($dsn);
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    #[Group('time-sensitive')]
    public function testReconnectsAfterTheServerEndedTheConnection()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);

        try {
            $store = new PdoStore($dsn.';application_name=sf_pdo_store');
            $store->save($key = new Key(__METHOD__));
            $this->assertTrue($pdo->query("SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE application_name = 'sf_pdo_store'")->fetchColumn());
            sleep(1);

            $this->assertTrue($store->exists($key));
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSaveCreatesTheTableInsidePostgresTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS lock_keys');

        try {
            $store = new PdoStore($pdo);

            $pdo->beginTransaction();
            $key = new Key(uniqid(__METHOD__, true));
            $store->save($key);
            $this->assertTrue($store->exists($key));
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $pdo->commit();

            $this->assertTrue($store->exists($key));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    #[DataProvider('provideKeyNamesThatPostgreSqlCannotStore')]
    public function testKeyNamesThatPostgreSqlCannotStore(array $resources)
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        try {
            $store = new PdoStore($pdo);
            $store->createTable();

            $keys = [];
            foreach ($resources as $resource) {
                $store->save($keys[] = new Key($resource));
            }

            foreach ($keys as $key) {
                $this->assertTrue($store->exists($key));
            }
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    public static function provideKeyNamesThatPostgreSqlCannotStore(): iterable
    {
        yield 'not UTF-8' => [["caf\xE9"]];
        yield 'null byte' => [["report\0a", "report\0b"]];
    }

    #[RequiresPhpExtension('pdo_mysql')]
    #[Group('integration')]
    public function testMysqlKeyNamesThatTheCollationComparesAsEqualAreDifferentLocks()
    {
        if (!$host = getenv('MYSQL_HOST')) {
            $this->markTestSkipped('Missing MYSQL_HOST env variable');
        }

        $params = [
            'host' => $host,
            'user' => getenv('MYSQL_USERNAME') ?: 'root',
            'password' => getenv('MYSQL_PASSWORD') ?: '',
            'dbname' => 'symfony_lock_test',
        ];
        $pdo = new \PDO('mysql:host='.$host, $params['user'], $params['password']);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS symfony_lock_test');

        try {
            [$store] = $this->createMysqlStore($params);

            $keys = [];
            foreach (['report', 'Report', 'cafe', 'café', "caf\xE9"] as $resource) {
                $store->save($keys[] = new Key($resource));
            }

            foreach ($keys as $key) {
                $this->assertTrue($store->exists($key));
            }
        } finally {
            $pdo->exec('DROP DATABASE IF EXISTS symfony_lock_test');
        }
    }

    #[DataProvider('provideKeyNamesThatAreHashed')]
    public function testKeyNamedAfterTheHashOfAnotherKeyIsADifferentLock(string $resource)
    {
        $store = $this->getStore();
        $key = new Key($resource);
        $hashKey = new Key(hash('sha256', $resource));

        $store->save($key);
        $store->save($hashKey);

        $this->assertTrue($store->exists($key));
        $this->assertTrue($store->exists($hashKey));

        $store->delete($key);
        $store->delete($hashKey);
    }

    public static function provideKeyNamesThatAreHashed(): iterable
    {
        yield 'uppercase' => ['Report'];
        yield 'longer than 64 chars' => [str_repeat('a', 65)];
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSaveDoesNotAbortSurroundingPostgresTransactionOnLockContention()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $resource = uniqid(__METHOD__, true);

        try {
            $store = new PdoStore($pdo);
            $store->createTable();

            $owner = new Key($resource);
            $store->save($owner);

            $pdo->beginTransaction();

            $contender = new Key($resource);
            try {
                $store->save($contender);
                $this->fail('LockConflictedException was expected.');
            } catch (LockConflictedException) {
                // expected
            }

            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn(), 'The surrounding transaction must remain usable after a lock conflict.');
            $pdo->rollBack();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSavePostgresRefreshesSameKeyInsideTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        try {
            $store = new PdoStore($pdo);
            $store->createTable();

            $key = new Key(uniqid(__METHOD__, true));
            $store->save($key);

            $pdo->beginTransaction();
            $store->save($key);
            $this->assertTrue($store->exists($key));
            $pdo->rollBack();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    public function testCloseClosesTheConnection()
    {
        $store = new PdoStore('sqlite:'.self::$dbFile);
        $key = new Key(__METHOD__);
        $store->save($key);
        $conn = \WeakReference::create((new \ReflectionProperty($store, 'conn'))->getValue($store));

        $store->close();
        $this->assertNull($conn->get());

        $this->assertTrue($store->exists($key));
        $store->delete($key);
        $this->assertFalse($store->exists($key));
    }

    public function testCloseKeepsAnInjectedConnection()
    {
        $pdo = new \PDO('sqlite:'.self::$dbFile);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store = new PdoStore($pdo);

        $store->close();

        $this->assertSame($pdo, (new \ReflectionProperty($store, 'conn'))->getValue($store));
    }

    #[DataProvider('provideIntegerExpirationDrivers')]
    public function testExpirationIsRoundedUpToTheNextSecond(string $driver, string $expiration)
    {
        $stmt = $this->createStub(\PDOStatement::class);
        $stmt->method('rowCount')->willReturn(1);

        $queries = [];
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')
            ->willReturnMap([
                [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
                [\PDO::ATTR_DRIVER_NAME, $driver],
            ]);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$queries, $stmt) {
            $queries[] = $sql;

            return $stmt;
        });

        $store = new PdoStore($pdo, [], 0);
        $key = new Key(__METHOD__);
        $store->save($key);
        $store->putOffExpiration($key, 300);

        $this->assertCount(2, $queries);
        $this->assertStringContainsString("VALUES (:id, :token, $expiration + 300)", $queries[0]);
        $this->assertStringContainsString("SET key_expiration = $expiration + 300)", $queries[1]);
    }

    public static function provideIntegerExpirationDrivers(): iterable
    {
        yield 'MySQL' => ['mysql', 'CEIL(UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1e6'];
        yield 'PostgreSQL' => ['pgsql', 'CEIL(CAST(EXTRACT(epoch FROM statement_timestamp()) AS DOUBLE PRECISION)'];
        yield 'Oracle' => ['oci', "CEIL((TRUNC(systimestamp AT TIME ZONE 'UTC', 'MI') - DATE '1970-01-01') * 86400 + EXTRACT(SECOND FROM systimestamp)"];
        yield 'SQL Server' => ['sqlsrv', "CEILING(CAST(DATEDIFF_BIG(ms, '1970-01-01', SYSUTCDATETIME()) AS FLOAT) / 1000.0"];
    }

    public function testSaveSucceedsWhenTheTableIsCreatedConcurrently()
    {
        $store = new class('sqlite::memory:') extends PdoStore {
            public function createTable(): void
            {
                parent::createTable();
                parent::createTable();
            }
        };
        $key = new Key(__METHOD__);

        $store->save($key);

        $this->assertTrue($store->exists($key));
    }

    public function testSaveThrowsTheCreationErrorWhenTheTableCannotBeCreated()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('PRAGMA query_only = 1');
        $store = new PdoStore($pdo);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('readonly database');

        $store->save(new Key(__METHOD__));
    }

    public function testSaveSucceedsWhenThePruneFailsOutsideATransaction()
    {
        $pdo = new \PDO('sqlite::memory:');
        $store = new PdoStore($pdo, [], 1.0);
        $store->createTable();
        $pdo->exec("INSERT INTO lock_keys VALUES ('expired', 'token', 0)");
        $pdo->exec("CREATE TRIGGER fail_prune BEFORE DELETE ON lock_keys BEGIN SELECT RAISE(ABORT, 'Prune failed'); END");
        $key = new Key(__METHOD__);

        $store->save($key);

        $this->assertTrue($store->exists($key));
    }

    public function testSaveThrowsWhenTheFailedPruneRollsBackTheTransaction()
    {
        $pdo = new \PDO('sqlite::memory:');
        $store = new PdoStore($pdo, [], 1.0);
        $store->createTable();
        $pdo->exec("INSERT INTO lock_keys VALUES ('expired', 'token', 0)");
        $pdo->exec("CREATE TRIGGER fail_prune BEFORE DELETE ON lock_keys BEGIN SELECT RAISE(ROLLBACK, 'Prune failed'); END");
        $pdo->beginTransaction();

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/Prune failed/');

        $store->save(new Key(__METHOD__));
    }

    public function testSaveConflictsWhenTheUpdateDeadlocksOutsideATransaction()
    {
        $deadlock = $this->createPdoException('40001', 1213);
        $store = new PdoStore($this->createFailingPdo($deadlock, false));

        try {
            $store->save(new Key(__METHOD__));
            $this->fail('The save should have failed.');
        } catch (LockConflictedException $e) {
            $this->assertSame($deadlock, $e->getPrevious());
        }
    }

    public function testSaveThrowsWhenTheUpdateDeadlocksInsideATransaction()
    {
        $deadlock = $this->createPdoException('40001', 1213);
        $store = new PdoStore($this->createFailingPdo($deadlock, true));

        $this->expectExceptionObject($deadlock);

        $store->save(new Key(__METHOD__));
    }

    public function testSaveThrowsWhenTheUpdateFailsWithoutDeadlock()
    {
        $failure = $this->createPdoException('HY000', 2006);
        $store = new PdoStore($this->createFailingPdo($failure, false));

        $this->expectExceptionObject($failure);

        $store->save(new Key(__METHOD__));
    }

    private function createPdoException(string $sqlState, int $code): \PDOException
    {
        $exception = new \PDOException('Statement failed');
        $exception->errorInfo = [$sqlState, $code, 'Statement failed'];

        return $exception;
    }

    private function createFailingPdo(\PDOException $exception, bool $inTransaction): \PDO
    {
        $stmt = $this->createStub(\PDOStatement::class);
        $stmt->method('execute')->willThrowException($exception);

        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')->willReturnMap([
            [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
            [\PDO::ATTR_DRIVER_NAME, 'mysql'],
        ]);
        $pdo->method('inTransaction')->willReturn($inTransaction);
        $pdo->method('prepare')->willReturn($stmt);

        return $pdo;
    }

    public function testPostgreSqlClockIsTheTimeOfTheStatement()
    {
        $stmt = $this->createStub(\PDOStatement::class);
        $stmt->method('rowCount')->willReturn(1);

        $queries = [];
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')
            ->willReturnMap([
                [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
                [\PDO::ATTR_DRIVER_NAME, 'pgsql'],
            ]);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$queries, $stmt) {
            $queries[] = $sql;

            return $stmt;
        });
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 0;
        });

        $store = new PdoStore($pdo, [], 1);
        $key = new Key(__METHOD__);
        $store->save($key);
        $store->putOffExpiration($key, 300);
        $store->exists($key);

        $this->assertCount(4, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('EXTRACT(epoch FROM statement_timestamp())', $sql);
            $this->assertStringNotContainsStringIgnoringCase('now()', $sql);
        }
    }

    public function testOracleClockCountsTheTimeOfDayOnce()
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->willReturnMap([
                [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
                [\PDO::ATTR_DRIVER_NAME, 'oci'],
            ]);
        $pdo->expects($this->once())
            ->method('prepare')
            ->with($this->stringContains("VALUES (:id, :token, CEIL((TRUNC(systimestamp AT TIME ZONE 'UTC', 'MI') - DATE '1970-01-01') * 86400 + EXTRACT(SECOND FROM systimestamp) + 300)"))
            ->willReturn($this->createStub(\PDOStatement::class));

        $store = new PdoStore($pdo, [], 0);
        $store->save(new Key(__METHOD__));
    }

    #[DataProvider('provideExpirationColumns')]
    public function testCreateTableUsesA64BitExpirationColumn(string $driver, string $column)
    {
        $queries = [];
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')
            ->willReturnMap([
                [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
                [\PDO::ATTR_DRIVER_NAME, $driver],
            ]);
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 0;
        });

        (new PdoStore($pdo))->createTable();

        $this->assertCount(1, $queries);
        $this->assertStringContainsString($column, $queries[0]);
    }

    public static function provideExpirationColumns(): iterable
    {
        yield 'MySQL' => ['mysql', 'key_expiration BIGINT UNSIGNED NOT NULL'];
        yield 'PostgreSQL' => ['pgsql', 'key_expiration BIGINT)'];
        yield 'SQL Server' => ['sqlsrv', 'key_expiration BIGINT)'];
        yield 'Oracle' => ['oci', 'key_expiration INTEGER)'];
        yield 'SQLite' => ['sqlite', 'key_expiration INTEGER)'];
    }
}
