<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Adapter;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractMySQLDriver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

#[RequiresPhpExtension('pdo_sqlite')]
#[Group('time-sensitive')]
class DoctrineDbalAdapterTest extends AdapterTestCase
{
    protected static string $dbFile;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_cache');
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dbFile);
    }

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new DoctrineDbalAdapter(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $this->getDbalConfig()), '', $defaultLifetime);
    }

    public function testClearPreservesPrefixesWithDifferentCase()
    {
        $pool = $this->createCachePool();
        $pool->save($pool->getItem('shop.item')->set(1));
        $pool->save($pool->getItem('SHOP.item')->set(2));

        $this->assertTrue($pool->clear('shop.'));
        $this->assertFalse($pool->hasItem('shop.item'));
        $this->assertSame(2, $pool->getItem('SHOP.item')->get());
    }

    public function testConfigureSchemaDecoratedDbalDriver()
    {
        if (file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $this->getDbalConfig());

        $middleware = $this->createStub(Middleware::class);
        $middleware
            ->method('wrap')
            ->willReturn(new class($connection->getDriver()) extends AbstractDriverMiddleware {});

        $config = $this->getDbalConfig();
        $config->setMiddlewares([$middleware]);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $config);

        $adapter = new DoctrineDbalAdapter($connection);
        $adapter->createTable();

        $item = $adapter->getItem('key');
        $item->set('value');
        $this->assertTrue($adapter->save($item));
    }

    public function testConfigureSchema()
    {
        if (file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $this->getDbalConfig());

        $adapter = new DoctrineDbalAdapter($connection);
        $schema = $adapter->configureSchema(new Schema(), $connection, static fn () => true);
        $this->assertTrue($schema->hasTable('cache_items'));
    }

    public function testConfigureSchemaDifferentDbalConnection()
    {
        if (file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }

        $otherConnection = $this->createConnection();

        $adapter = $this->createCachePool();
        $schema = $adapter->configureSchema(new Schema(), $otherConnection, static fn () => false);
        $this->assertFalse($schema->hasTable('cache_items'));
    }

    public function testConfigureSchemaTableExists()
    {
        if (file_exists(self::$dbFile)) {
            @unlink(self::$dbFile);
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $this->getDbalConfig());
        if (method_exists(Schema::class, 'edit')) {
            $schema = (new Schema())->edit()->addTable(new \Doctrine\DBAL\Schema\Table('cache_items'))->create();
        } else {
            $schema = new Schema();
            $schema->createTable('cache_items');
        }

        $adapter = new DoctrineDbalAdapter($connection);
        $schema = $adapter->configureSchema($schema, $connection, static fn () => true);
        $table = $schema->getTable('cache_items');
        $this->assertSame([], $table->getColumns(), 'The table was not overwritten');
    }

    #[DataProvider('provideDsnWithSQLite')]
    public function testDsnWithSQLite(string $dsn, ?string $file = null)
    {
        try {
            $pool = new DoctrineDbalAdapter($dsn);

            $item = $pool->getItem('key');
            $item->set('value');
            $this->assertTrue($pool->save($item));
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

        try {
            $pool = new DoctrineDbalAdapter('pgsql://postgres:password@'.$host);

            $item = $pool->getItem('key');
            $item->set('value');
            $this->assertTrue($pool->save($item));
        } finally {
            $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testClearInsidePostgreSQLTransactionDoesNotBlockOtherConnections()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $params = ['driver' => 'pdo_pgsql', 'host' => $host, 'user' => 'postgres', 'password' => 'password'];
        $conn = DriverManager::getConnection($params, $config);

        try {
            $pool = new DoctrineDbalAdapter($conn);
            $pool->createTable();
            $pool->save($pool->getItem('key')->set('value'));

            $other = DriverManager::getConnection($params, $config);
            $other->executeStatement("SET statement_timeout = '1s'");
            $otherPool = new DoctrineDbalAdapter($other);

            $conn->beginTransaction();
            $this->assertTrue($pool->clear());
            $this->assertTrue($otherPool->hasItem('key'));
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[RequiresPhpExtension('pdo_mysql')]
    #[Group('integration')]
    public function testClearKeepsTheMySQLTransactionOpen()
    {
        if (!$host = getenv('MYSQL_HOST')) {
            $this->markTestSkipped('Missing MYSQL_HOST env variable');
        }

        $user = getenv('MYSQL_USERNAME') ?: 'root';
        $password = getenv('MYSQL_PASSWORD') ?: '';
        $root = new \PDO('mysql:host='.$host, $user, $password);
        $root->exec('CREATE DATABASE IF NOT EXISTS symfony_cache_test');
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $conn = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $host, 'user' => $user, 'password' => $password, 'dbname' => 'symfony_cache_test'], $config);

        try {
            $conn->executeStatement('CREATE TABLE orders (id INT PRIMARY KEY) ENGINE = InnoDB');
            $pool = new DoctrineDbalAdapter($conn);
            $pool->createTable();
            $pool->save($pool->getItem('key')->set('value'));

            $conn->beginTransaction();
            $conn->executeStatement('INSERT INTO orders VALUES (1)');
            $this->assertTrue($pool->clear());
            $this->assertFalse($pool->hasItem('key'));
            $conn->rollBack();

            $this->assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM orders'));
            $this->assertTrue($pool->hasItem('key'));
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $root->exec('DROP DATABASE IF EXISTS symfony_cache_test');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testLifetimeEndingAfter2038WithPostgreSQL()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');

        try {
            $pool = new DoctrineDbalAdapter('pgsql://postgres:password@'.$host);
            $pool->save($pool->getItem('long')->set('value')->expiresAfter(86400 * 365 * 20));
            $pool->save($pool->getItem('short')->set('value')->expiresAfter(1));

            sleep(2);

            $this->assertTrue($pool->getItem('long')->isHit());
            $this->assertTrue($pool->hasItem('long'));
            $this->assertTrue($pool->prune());
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM cache_items')->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[Group('integration')]
    #[DataProvider('providePostgreSQLDrivers')]
    public function testSaveCreatesTheTableInsidePostgreSQLTransaction(string $driver)
    {
        $conn = $this->createPostgreSQLConnection($driver);
        $conn->executeStatement('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new DoctrineDbalAdapter($conn);
            $item = $pool->getItem('key');

            $conn->beginTransaction();
            $this->assertTrue($pool->save($item->set('value')));
            $this->assertSame('alive', $conn->fetchOne("SELECT 'alive'"));
            $conn->commit();

            $this->assertSame('value', $pool->getItem('key')->get());
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS cache_items');
        }
    }

    public static function providePostgreSQLDrivers(): iterable
    {
        yield 'pdo_pgsql' => ['pdo_pgsql'];
        yield 'pgsql' => ['pgsql'];
    }

    #[Group('integration')]
    #[DataProvider('provideOperationsOnMissingTable')]
    public function testMissingTableDoesNotAbortPostgreSQLTransaction(\Closure $operation)
    {
        $conn = $this->createPostgreSQLConnection();
        $conn->executeStatement('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new DoctrineDbalAdapter($conn);

            $conn->beginTransaction();
            $operation($pool);
            $this->assertSame('alive', $conn->fetchOne("SELECT 'alive'"));
            $this->assertTrue($pool->save($pool->getItem('key')->set('value')));
            $conn->commit();

            $this->assertSame('value', $pool->getItem('key')->get());
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS cache_items');
        }
    }

    public static function provideOperationsOnMissingTable(): iterable
    {
        yield 'getItem' => [static fn (DoctrineDbalAdapter $pool) => $pool->getItem('key')];
        yield 'getItems' => [static fn (DoctrineDbalAdapter $pool) => iterator_to_array($pool->getItems(['key1', 'key2']))];
        yield 'hasItem' => [static fn (DoctrineDbalAdapter $pool) => $pool->hasItem('key')];
        yield 'deleteItem' => [static fn (DoctrineDbalAdapter $pool) => $pool->deleteItem('key')];
        yield 'clear' => [static fn (DoctrineDbalAdapter $pool) => $pool->clear()];
        yield 'clear prefix' => [static fn (DoctrineDbalAdapter $pool) => $pool->clear('prefix')];
        yield 'prune' => [static fn (DoctrineDbalAdapter $pool) => $pool->prune()];
    }

    #[RequiresPhp('>=8.5.0')]
    #[Group('integration')]
    public function testGetItemsWithLazyFetchingInsidePostgreSQLTransaction()
    {
        $conn = $this->createPostgreSQLConnection('pdo_pgsql', [\PDO::ATTR_PREFETCH => 0]);
        $conn->executeStatement('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new DoctrineDbalAdapter($conn);
            $pool->save($pool->getItem('foo')->set('foo'));
            $pool->save($pool->getItem('bar')->set('bar'));

            $conn->beginTransaction();
            $values = \array_map(static fn ($item) => $item->get(), iterator_to_array($pool->getItems(['foo', 'bar'])));
            $conn->commit();

            $this->assertSame(['foo' => 'foo', 'bar' => 'bar'], $values);
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[Group('integration')]
    public function testFailedDeleteOfExpiredItemDoesNotAbortPostgreSQLTransaction()
    {
        $conn = $this->createPostgreSQLConnection();
        $other = $this->createPostgreSQLConnection();
        $conn->executeStatement('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new DoctrineDbalAdapter($conn);
            $pool->createTable();
            $conn->executeStatement("INSERT INTO cache_items (item_id, item_data, item_lifetime, item_time) VALUES ('key', 'value', 1, 0)");

            $other->beginTransaction();
            $other->executeStatement("UPDATE cache_items SET item_time = 0 WHERE item_id = 'key'");

            $conn->beginTransaction();
            $conn->executeStatement("SET LOCAL lock_timeout = '100ms'");
            $this->assertFalse($pool->getItem('key')->isHit());
            $this->assertSame('alive', $conn->fetchOne("SELECT 'alive'"));
            $conn->commit();
        } finally {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $conn->executeStatement('DROP TABLE IF EXISTS cache_items');
        }
    }

    public function testLifetimeIsNotAddedToTimeOnPostgreSQL()
    {
        $queries = [];
        $result = $this->createStub(Result::class);
        $result->method('fetchAllNumeric')->willReturn([['key', null]]);

        $conn = $this->createStub(Connection::class);
        $conn->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $conn->method('executeQuery')->willReturnCallback(static function (string $sql) use (&$queries, $result) {
            $queries[] = $sql;

            return $result;
        });
        $conn->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 1;
        });

        $pool = new DoctrineDbalAdapter($conn);

        $this->assertFalse($pool->hasItem('key'));
        $this->assertFalse($pool->getItem('key')->isHit());
        $this->assertTrue($pool->prune());

        $this->assertCount(4, $queries);
        foreach ($queries as $query) {
            $this->assertStringNotContainsString('item_lifetime + item_time', $query);
        }
    }

    public function testSaveWithinActiveTransactionUsesSavepoint()
    {
        $dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_savepoint');
        try {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile], $this->getDbalConfig());
            $adapter = new DoctrineDbalAdapter($connection);
            $adapter->createTable();

            $connection->beginTransaction();
            $item = $adapter->getItem('savepoint_key');
            $item->set('savepoint_value');
            $adapter->save($item);

            $this->assertTrue($connection->isTransactionActive(), 'Outer transaction must still be active after cache save');
            $connection->commit();

            $this->assertSame('savepoint_value', $adapter->getItem('savepoint_key')->get());
        } finally {
            @unlink($dbFile);
        }
    }

    public function testSavepointIsRolledBackOnFailure()
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $conn->expects($this->once())->method('createSavepoint')->with('cache_save');
        $conn->expects($this->once())->method('rollbackSavepoint')->with('cache_save');
        $conn->expects($this->never())->method('releaseSavepoint');
        $conn->method('prepare')->willThrowException(new \RuntimeException('DB error'));

        $adapter = new DoctrineDbalAdapter($conn);

        $doSave = new \ReflectionMethod($adapter, 'doSave');

        $this->expectException(\RuntimeException::class);
        $doSave->invoke($adapter, ['key' => 'value'], 0);
    }

    public function testDsnIsNotExposedInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            new DoctrineDbalAdapter('pgsql://user:s3cr3t@localhost/db', 'invalid:namespace');
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    protected function isPruned(DoctrineDbalAdapter $cache, string $name): bool
    {
        $o = new \ReflectionObject($cache);
        $connProp = $o->getProperty('conn');

        /** @var Connection $conn */
        $conn = $connProp->getValue($cache);
        $result = $conn->executeQuery('SELECT 1 FROM cache_items WHERE item_id LIKE ?', [\sprintf('%%%s', $name)]);

        return 1 !== (int) $result->fetchOne();
    }

    private function createConnection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $driver = $this->createStub(AbstractMySQLDriver::class);
        $connection
            ->method('getDriver')
            ->willReturn($driver);

        return $connection;
    }

    private function getDbalConfig(): Configuration
    {
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        return $config;
    }

    public function testShutdownResetClosesTheConnectionCreatedFromADsn()
    {
        $cache = new DoctrineDbalAdapter('sqlite://localhost/'.self::$dbFile);
        $cache->save($cache->getItem('foo')->set('bar'));
        $connection = (new \ReflectionProperty($cache, 'conn'))->getValue($cache);

        $cache->reset();
        $this->assertTrue($connection->isConnected());

        $cache->reset(true);
        $this->assertFalse($connection->isConnected());

        $this->assertSame('bar', $cache->getItem('foo')->get());
    }

    public function testShutdownResetKeepsAConnectionPassedToTheConstructor()
    {
        $cache = new DoctrineDbalAdapter($connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$dbFile], $this->getDbalConfig()));
        $cache->save($cache->getItem('foo')->set('bar'));
        $cache->reset(true);

        $this->assertTrue($connection->isConnected());
    }

    private function createPostgreSQLConnection(string $driver = 'pdo_pgsql', array $driverOptions = []): Connection
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        if (!\extension_loaded($driver)) {
            $this->markTestSkipped(\sprintf('Extension "%s" is required.', $driver));
        }

        return DriverManager::getConnection(['driver' => $driver, 'host' => $host, 'user' => 'postgres', 'password' => 'password', 'driverOptions' => $driverOptions], $this->getDbalConfig());
    }
}
