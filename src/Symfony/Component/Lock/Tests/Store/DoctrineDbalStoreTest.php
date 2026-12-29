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
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\ReadOnlyException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\DoctrineDbalStore;
use Symfony\Component\Lock\Test\AbstractStoreTestCase;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineDbalStoreTest extends AbstractStoreTestCase
{
    use ExpiringStoreTestTrait;
    use FreshKeyTestTrait;
    use MysqlDaylightSavingTimeTestTrait;

    protected static string $dbFile;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_lock');

        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $store = new DoctrineDbalStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $config));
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
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new DoctrineDbalStore($connection);
        $key = new Key(__METHOD__);
        $other = new Key(__METHOD__);
        $store->save($key);
        $connection->executeStatement('UPDATE lock_keys SET key_expiration = 0');
        $store->save($other);
        $connection->executeStatement('UPDATE lock_keys SET key_expiration = 0');

        $this->expectException(LockConflictedException::class);
        $store->putOffExpiration($key, 30);
    }

    public function testRefreshAnExpiredLockThatNobodyElseAcquired()
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new DoctrineDbalStore($connection);
        $key = new Key(__METHOD__);
        $store->save($key);
        $connection->executeStatement('UPDATE lock_keys SET key_expiration = 0');
        $this->assertFalse($store->exists($key));

        $store->putOffExpiration($key, 30);

        $this->assertTrue($store->exists($key));
    }

    public function getStore(): PersistingStoreInterface
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $config);
        // On a busy disk, the flushes and the journal file can take longer than the TTL of the locks
        $conn->executeStatement('PRAGMA synchronous = OFF');
        $conn->executeStatement('PRAGMA journal_mode = MEMORY');

        return new DoctrineDbalStore($conn);
    }

    protected function createMysqlStore(array $params): array
    {
        $config = new Configuration();
        if (class_exists(DefaultSchemaManagerFactory::class)) {
            $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        }
        $conn = DriverManager::getConnection(['driver' => 'pdo_mysql'] + $params, $config);

        return [new DoctrineDbalStore($conn, [], 0.0), $conn->executeStatement(...)];
    }

    public function testAbortAfterExpiration()
    {
        $this->markTestSkipped('Pdo expects a TTL greater than 1 sec. Simulating a slow network is too hard');
    }

    #[DataProvider('provideDsnWithSQLite')]
    public function testDsnWithSQLite(string $dsn, ?string $file = null)
    {
        $key = new Key(__METHOD__);

        try {
            $store = new DoctrineDbalStore($dsn);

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
        yield 'SQLite file' => ['sqlite://localhost/'.$dbFile.'1', $dbFile.'1'];
        yield 'SQLite3 file' => ['sqlite3:///'.$dbFile.'3', $dbFile.'3'];
        yield 'SQLite in memory' => ['sqlite://localhost/:memory:'];
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testDsnWithPostgreSQL()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $key = new Key(__METHOD__);

        try {
            $store = new DoctrineDbalStore('pgsql://postgres:password@'.$host);

            $store->save($key);
            $this->assertTrue($store->exists($key));
        } finally {
            $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
            $pdo->exec('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSaveDoesNotAbortSurroundingPostgresTransactionOnLockContention()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $config = new Configuration();
        if (class_exists(DefaultSchemaManagerFactory::class)) {
            $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        }
        $conn = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $host,
            'user' => 'postgres',
            'password' => 'password',
        ], $config);

        $resource = uniqid(__METHOD__, true);

        try {
            $store = new DoctrineDbalStore($conn);
            $store->createTable();

            $owner = new Key($resource);
            $store->save($owner);

            $conn->beginTransaction();

            $contender = new Key($resource);
            try {
                $store->save($contender);
                $this->fail('LockConflictedException was expected.');
            } catch (LockConflictedException) {
                // expected
            }

            $this->assertSame('alive', $conn->fetchOne("SELECT 'alive'"), 'The surrounding transaction must remain usable after a lock conflict.');
            $conn->rollBack();
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSavePostgresRefreshesSameKeyInsideTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $config = new Configuration();
        if (class_exists(DefaultSchemaManagerFactory::class)) {
            $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        }
        $conn = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $host,
            'user' => 'postgres',
            'password' => 'password',
        ], $config);

        try {
            $store = new DoctrineDbalStore($conn);
            $store->createTable();

            $key = new Key(uniqid(__METHOD__, true));
            $store->save($key);

            $conn->beginTransaction();
            $store->save($key);
            $this->assertTrue($store->exists($key));
            $conn->rollBack();
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS lock_keys');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSaveCreatesTheTableInsidePostgresTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $config = new Configuration();
        if (class_exists(DefaultSchemaManagerFactory::class)) {
            $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        }
        $conn = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $host,
            'user' => 'postgres',
            'password' => 'password',
        ], $config);
        $conn->executeStatement('DROP TABLE IF EXISTS lock_keys');

        try {
            $store = new DoctrineDbalStore($conn);

            $conn->beginTransaction();
            $key = new Key(uniqid(__METHOD__, true));
            $store->save($key);
            $this->assertTrue($store->exists($key));
            $this->assertSame('alive', $conn->fetchOne("SELECT 'alive'"));
            $conn->commit();

            $this->assertTrue($store->exists($key));
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS lock_keys');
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

        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $conn = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $host,
            'user' => 'postgres',
            'password' => 'password',
        ], $config);

        try {
            $store = new DoctrineDbalStore($conn);
            $store->createTable();

            $keys = [];
            foreach ($resources as $resource) {
                $store->save($keys[] = new Key($resource));
            }

            foreach ($keys as $key) {
                $this->assertTrue($store->exists($key));
            }
        } finally {
            $conn->executeStatement('DROP TABLE IF EXISTS lock_keys');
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

    /**
     * @param class-string<AbstractPlatform>
     */
    #[DataProvider('providePlatforms')]
    public function testCreatesTableInTransaction(string $platform)
    {
        $conn = $this->createMock(Connection::class);

        $series = [
            [$this->stringContains('INSERT INTO'), $this->createStub(TableNotFoundException::class)],
            [$this->matches('create sql stmt'), 1],
            [$this->stringContains('INSERT INTO'), 1],
        ];

        $conn->expects($this->atLeast(3))
            ->method('executeStatement')
            ->willReturnCallback(static function ($sql) use (&$series) {
                if ([$constraint, $return] = array_shift($series)) {
                    $constraint->evaluate($sql);
                }

                if ($return instanceof \Exception) {
                    throw $return;
                }

                return $return ?? 1;
            })
        ;

        $conn->method('isTransactionActive')
            ->willReturn(true);

        $platform = $this->createStub($platform);
        $platform->method('getCreateTablesSQL')
            ->willReturn(['create sql stmt']);

        $conn->method('getDatabasePlatform')
            ->willReturn($platform);

        $store = new DoctrineDbalStore($conn);

        $key = new Key(__METHOD__);

        $store->save($key);
    }

    public static function providePlatforms(): \Generator
    {
        yield [PostgreSQLPlatform::class];
        yield [SQLitePlatform::class];
        yield [SQLServerPlatform::class];
    }

    public function testTableCreationInTransactionNotSupported()
    {
        $conn = $this->createMock(Connection::class);

        $series = [
            [$this->stringContains('INSERT INTO'), $this->createStub(TableNotFoundException::class)],
            [$this->stringContains('INSERT INTO'), 1],
        ];

        $conn->expects($this->atLeast(2))
            ->method('executeStatement')
            ->willReturnCallback(static function ($sql) use (&$series) {
                if ([$constraint, $return] = array_shift($series)) {
                    $constraint->evaluate($sql);
                }

                if ($return instanceof \Exception) {
                    throw $return;
                }

                return $return ?? 1;
            })
        ;

        $conn->method('isTransactionActive')
            ->willReturn(true);

        $platform = $this->createStub(AbstractPlatform::class);
        $platform->method('getCreateTablesSQL')
            ->willReturn(['create sql stmt']);

        $conn->expects($this->atLeast(2))
            ->method('getDatabasePlatform');

        $store = new DoctrineDbalStore($conn);

        $key = new Key(__METHOD__);

        $store->save($key);
    }

    public function testCreatesTableOutsideTransaction()
    {
        $conn = $this->createMock(Connection::class);

        $series = [
            [$this->stringContains('INSERT INTO'), $this->createStub(TableNotFoundException::class)],
            [$this->matches('create sql stmt'), 1],
            [$this->stringContains('INSERT INTO'), 1],
        ];

        $conn->expects($this->atLeast(3))
            ->method('executeStatement')
            ->willReturnCallback(static function ($sql) use (&$series) {
                if ([$constraint, $return] = array_shift($series)) {
                    $constraint->evaluate($sql);
                }

                if ($return instanceof \Exception) {
                    throw $return;
                }

                return $return ?? 1;
            })
        ;

        $conn->method('isTransactionActive')
            ->willReturn(false);

        $platform = $this->createStub(AbstractPlatform::class);
        $platform->method('getCreateTablesSQL')
            ->willReturn(['create sql stmt']);

        $conn->method('getDatabasePlatform')
            ->willReturn($platform);

        $store = new DoctrineDbalStore($conn);

        $key = new Key(__METHOD__);

        $store->save($key);
    }

    public function testDsnIsNotExposedInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            new DoctrineDbalStore('pgsql://user:s3cr3t@localhost/db', [], 2.0);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testConfigureSchemaDifferentDatabase()
    {
        $conn = $this->createStub(Connection::class);
        $dbalStore = new DoctrineDbalStore($conn);
        $schema = $dbalStore->configureSchema(new Schema(), static fn () => false);
        $this->assertFalse($schema->hasTable('lock_keys'));
    }

    public function testConfigureSchemaSameDatabase()
    {
        $conn = $this->createStub(Connection::class);
        $dbalStore = new DoctrineDbalStore($conn);
        $schema = $dbalStore->configureSchema(new Schema(), static fn () => true);
        $this->assertTrue($schema->hasTable('lock_keys'));
    }

    public function testConfigureSchemaTableExists()
    {
        if (method_exists(Schema::class, 'edit')) {
            $schema = (new Schema())->edit()->addTable(new \Doctrine\DBAL\Schema\Table('lock_keys'))->create();
        } else {
            $schema = new Schema();
            $schema->createTable('lock_keys');
        }

        $conn = $this->createStub(Connection::class);
        $dbalStore = new DoctrineDbalStore($conn);
        $schema = $dbalStore->configureSchema($schema, static fn () => true);
        $table = $schema->getTable('lock_keys');
        $this->assertSame([], $table->getColumns(), 'The table was not overwritten');
    }

    public function testCloseClosesTheConnection()
    {
        $store = new DoctrineDbalStore('sqlite://localhost/'.self::$dbFile);
        $conn = (new \ReflectionProperty($store, 'conn'))->getValue($store);
        $key = new Key(__METHOD__);
        $store->save($key);
        $this->assertTrue($conn->isConnected());

        $store->close();
        $this->assertFalse($conn->isConnected());

        $this->assertTrue($store->exists($key));
        $store->delete($key);
        $this->assertFalse($store->exists($key));
    }

    public function testCloseKeepsAnInjectedConnection()
    {
        $store = $this->getStore();
        $conn = (new \ReflectionProperty($store, 'conn'))->getValue($store);
        $key = new Key(__METHOD__);
        $store->save($key);

        $store->close();

        $this->assertTrue($conn->isConnected());
        $store->delete($key);
    }

    /**
     * @param class-string<AbstractPlatform> $platform
     */
    #[DataProvider('provideIntegerExpirationPlatforms')]
    public function testExpirationIsRoundedUpToTheNextSecond(string $platform, string $expiration)
    {
        $result = $this->createStub(Result::class);
        $result->method('rowCount')->willReturn(1);

        $queries = [];
        $conn = $this->createStub(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn($this->createStub($platform));
        $conn->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 1;
        });
        $conn->method('executeQuery')->willReturnCallback(static function (string $sql) use (&$queries, $result) {
            $queries[] = $sql;

            return $result;
        });

        $store = new DoctrineDbalStore($conn, [], 0);
        $key = new Key(__METHOD__);
        $store->save($key);
        $store->putOffExpiration($key, 300);

        $this->assertCount(2, $queries);
        $this->assertStringContainsString("VALUES (?, ?, $expiration + 300)", $queries[0]);
        $this->assertStringContainsString("SET key_expiration = $expiration + ", $queries[1]);
    }

    public static function provideIntegerExpirationPlatforms(): iterable
    {
        yield 'MySQL' => [AbstractMySQLPlatform::class, 'CEIL(UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1e6'];
        yield 'PostgreSQL' => [PostgreSQLPlatform::class, 'CEIL(CAST(EXTRACT(epoch FROM statement_timestamp()) AS DOUBLE PRECISION)'];
        yield 'Oracle' => [OraclePlatform::class, "CEIL((TRUNC(systimestamp AT TIME ZONE 'UTC', 'MI') - DATE '1970-01-01') * 86400 + EXTRACT(SECOND FROM systimestamp)"];
        yield 'SQL Server' => [SQLServerPlatform::class, "CEILING(CAST(DATEDIFF_BIG(ms, '1970-01-01', SYSUTCDATETIME()) AS FLOAT) / 1000.0"];
    }

    public function testSaveSucceedsWhenTheTableIsCreatedConcurrently()
    {
        $store = new class('sqlite://localhost/:memory:') extends DoctrineDbalStore {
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
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $conn->executeStatement('PRAGMA query_only = 1');
        $store = new DoctrineDbalStore($conn);

        $this->expectException(ReadOnlyException::class);
        $this->expectExceptionMessage('readonly database');

        $store->save(new Key(__METHOD__));
    }

    public function testSaveSucceedsWhenThePruneFailsOutsideATransaction()
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $store = new DoctrineDbalStore($conn, [], 1.0);
        $store->createTable();
        $conn->executeStatement("INSERT INTO lock_keys VALUES ('expired', 'token', 0)");
        $conn->executeStatement("CREATE TRIGGER fail_prune BEFORE DELETE ON lock_keys BEGIN SELECT RAISE(ABORT, 'Prune failed'); END");
        $key = new Key(__METHOD__);

        $store->save($key);

        $this->assertTrue($store->exists($key));
    }

    public function testSaveThrowsWhenThePruneLosesTheConnectionInsideATransaction()
    {
        $failure = $this->createStub(Driver\Exception::class);

        $driverConnection = $this->createStub(Driver\Connection::class);
        $driverConnection->method('exec')->willThrowException($failure);

        $exceptionConverter = $this->createStub(Driver\API\ExceptionConverter::class);
        $exceptionConverter->method('convert')->willReturn(new ConnectionLost($failure, null));

        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($driverConnection);
        $driver->method('getDatabasePlatform')->willReturn($this->createStub(AbstractMySQLPlatform::class));
        $driver->method('getExceptionConverter')->willReturn($exceptionConverter);

        $conn = new Connection([], $driver);
        $conn->beginTransaction();
        $store = new DoctrineDbalStore($conn, [], 1.0);

        $this->expectException(ConnectionLost::class);

        $store->save(new Key(__METHOD__));
    }

    public function testSaveConflictsWhenTheUpdateDeadlocksOutsideATransaction()
    {
        $deadlock = new DeadlockException($this->createStub(Driver\Exception::class), null);
        $store = new DoctrineDbalStore($this->createDeadlockedConnection($deadlock, false));

        try {
            $store->save(new Key(__METHOD__));
            $this->fail('The save should have failed.');
        } catch (LockConflictedException $e) {
            $this->assertSame($deadlock, $e->getPrevious());
        }
    }

    public function testSaveThrowsWhenTheUpdateDeadlocksInsideATransaction()
    {
        $deadlock = new DeadlockException($this->createStub(Driver\Exception::class), null);
        $store = new DoctrineDbalStore($this->createDeadlockedConnection($deadlock, true));

        $this->expectExceptionObject($deadlock);

        $store->save(new Key(__METHOD__));
    }

    public function testPutOffExpirationThrowsOnDeadlock()
    {
        $deadlock = new DeadlockException($this->createStub(Driver\Exception::class), null);
        $store = new DoctrineDbalStore($this->createDeadlockedConnection($deadlock, false));

        $key = new Key(__METHOD__);
        $key->setState(DoctrineDbalStore::class, 'token');

        $this->expectExceptionObject($deadlock);

        $store->putOffExpiration($key, 300);
    }

    private function createDeadlockedConnection(DeadlockException $deadlock, bool $inTransaction): Connection
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn($this->createStub(AbstractMySQLPlatform::class));
        $conn->method('isTransactionActive')->willReturn($inTransaction);
        $conn->method('executeStatement')->willThrowException($deadlock);
        $conn->method('executeQuery')->willThrowException($deadlock);

        return $conn;
    }

    #[DataProvider('provideStatementsOnALostConnection')]
    public function testStatementRunsAgainWhenTheConnectionIsLost(string $platform, \Closure $operation)
    {
        $store = new DoctrineDbalStore($this->createConnectionLosingTheFirstStatement($platform, false), [], 0.0);
        $key = new Key(__METHOD__);
        $key->setState(DoctrineDbalStore::class, 'token');

        $this->assertNotFalse($operation($store, $key));
    }

    public static function provideStatementsOnALostConnection(): iterable
    {
        yield 'save' => [AbstractMySQLPlatform::class, static fn (DoctrineDbalStore $store, Key $key) => $store->save($key)];
        yield 'save on PostgreSQL' => [PostgreSQLPlatform::class, static fn (DoctrineDbalStore $store, Key $key) => $store->save($key)];
        yield 'putOffExpiration' => [AbstractMySQLPlatform::class, static fn (DoctrineDbalStore $store, Key $key) => $store->putOffExpiration($key, 300)];
        yield 'delete' => [AbstractMySQLPlatform::class, static fn (DoctrineDbalStore $store, Key $key) => $store->delete($key)];
        yield 'exists' => [AbstractMySQLPlatform::class, static fn (DoctrineDbalStore $store, Key $key) => $store->exists($key)];
    }

    #[DataProvider('provideStatementsOnALostConnection')]
    public function testLosingTheConnectionInsideATransactionIsReported(string $platform, \Closure $operation)
    {
        $store = new DoctrineDbalStore($this->createConnectionLosingTheFirstStatement($platform, true), [], 0.0);
        $key = new Key(__METHOD__);
        $key->setState(DoctrineDbalStore::class, 'token');

        $this->expectException(ConnectionLost::class);

        $operation($store, $key);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    #[Group('integration')]
    public function testSaveAfterMysqlEndedTheConnection()
    {
        if (!$host = getenv('MYSQL_HOST')) {
            $this->markTestSkipped('Missing MYSQL_HOST env variable');
        }

        $params = ['driver' => 'pdo_mysql', 'host' => $host, 'user' => getenv('MYSQL_USERNAME') ?: 'root', 'password' => getenv('MYSQL_PASSWORD') ?: ''];
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $admin = DriverManager::getConnection($params, $config);
        $admin->executeStatement('CREATE DATABASE IF NOT EXISTS symfony_lock_test');

        try {
            $conn = DriverManager::getConnection($params + ['dbname' => 'symfony_lock_test'], $config);
            $store = new DoctrineDbalStore($conn, [], 0.0);
            $store->createTable();
            $admin->executeStatement('KILL '.$conn->fetchOne('SELECT CONNECTION_ID()'));

            $store->save($key = new Key(__METHOD__));

            $this->assertTrue($store->exists($key));
        } finally {
            $admin->executeStatement('DROP DATABASE IF EXISTS symfony_lock_test');
        }
    }

    public function testPostgreSqlClockIsTheTimeOfTheStatement()
    {
        $result = $this->createStub(Result::class);
        $result->method('rowCount')->willReturn(1);

        $queries = [];
        $conn = $this->createStub(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn($this->createStub(PostgreSQLPlatform::class));
        $conn->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 1;
        });
        $conn->method('executeQuery')->willReturnCallback(static function (string $sql) use (&$queries, $result) {
            $queries[] = $sql;

            return $result;
        });
        $conn->method('fetchOne')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 1;
        });

        $store = new DoctrineDbalStore($conn, [], 1);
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
        $conn = $this->createMock(Connection::class);
        $conn->method('getDatabasePlatform')
            ->willReturn($this->createStub(OraclePlatform::class));
        $conn->expects($this->once())
            ->method('executeStatement')
            ->with($this->stringContains("VALUES (?, ?, CEIL((TRUNC(systimestamp AT TIME ZONE 'UTC', 'MI') - DATE '1970-01-01') * 86400 + EXTRACT(SECOND FROM systimestamp) + 300)"))
            ->willReturn(1);

        $store = new DoctrineDbalStore($conn, [], 0);
        $store->save(new Key(__METHOD__));
    }

    /**
     * @param class-string<AbstractPlatform> $platform
     */
    #[DataProvider('provideExpirationColumns')]
    public function testCreateTableUsesA64BitExpirationColumn(string $platform, string $column)
    {
        $queries = [];
        $conn = $this->createStub(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn(new $platform());
        $conn->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 0;
        });

        (new DoctrineDbalStore($conn))->createTable();

        $this->assertCount(1, $queries);
        $this->assertStringContainsString($column, $queries[0]);
    }

    public static function provideExpirationColumns(): iterable
    {
        yield 'MySQL' => [MySQLPlatform::class, 'key_expiration BIGINT UNSIGNED NOT NULL'];
        yield 'PostgreSQL' => [PostgreSQLPlatform::class, 'key_expiration BIGINT NOT NULL'];
        yield 'SQL Server' => [SQLServerPlatform::class, 'key_expiration BIGINT NOT NULL'];
        yield 'Oracle' => [OraclePlatform::class, 'key_expiration NUMBER(20) NOT NULL'];
        yield 'SQLite' => [SQLitePlatform::class, 'key_expiration BIGINT UNSIGNED NOT NULL'];
    }

    public function testPutOffExpirationKeepsTheFractionalPartOfTheTtl()
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $config);

        $key = new Key(__METHOD__);
        $store = new DoctrineDbalStore($conn);

        $store->save($key);
        $now = microtime(true);
        $store->putOffExpiration($key, 1.9);

        $expiration = $conn->fetchOne('SELECT key_expiration FROM lock_keys WHERE key_token = ?', [$key->getState(DoctrineDbalStore::class)]);

        $this->assertGreaterThan($now + 1.5, $expiration);
    }

    private function createConnectionLosingTheFirstStatement(string $platform, bool $inTransaction): Connection
    {
        $lost = $insertLost = false;
        $run = function (mixed $result) use (&$lost) {
            if (!$lost) {
                $lost = true;

                throw new ConnectionLost($this->createStub(Driver\Exception::class), null);
            }

            return $result;
        };

        $result = $this->createStub(Result::class);
        $result->method('rowCount')->willReturnCallback(static function () use (&$insertLost) { return $insertLost ? 0 : 1; });

        $conn = $this->createStub(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn($this->createStub($platform));
        $conn->method('isTransactionActive')->willReturn($inTransaction);
        $conn->method('executeStatement')->willReturnCallback(static function () use ($run, &$insertLost) {
            $insertLost = true;
            $run(1);
            $insertLost = false;

            return 1;
        });
        $conn->method('executeQuery')->willReturnCallback(static fn () => $run($result));
        $conn->method('delete')->willReturnCallback(static fn () => $run(1));
        $conn->method('fetchOne')->willReturnCallback(static function () use ($run, &$insertLost) { return $run(!$insertLost); });

        return $conn;
    }
}
