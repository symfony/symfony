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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

#[RequiresPhpExtension('pdo_sqlite')]
#[Group('time-sensitive')]
class PdoAdapterTest extends AdapterTestCase
{
    protected static string $dbFile;

    public static function setUpBeforeClass(): void
    {
        self::$dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_cache');

        $pool = new PdoAdapter('sqlite:'.self::$dbFile);
        $pool->createTable();
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dbFile);
    }

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new PdoAdapter('sqlite:'.self::$dbFile, 'ns', $defaultLifetime);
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

    public function testCreateConnectionReturnsStringWithLazyTrue()
    {
        self::assertSame('sqlite:'.self::$dbFile, AbstractAdapter::createConnection('sqlite:'.self::$dbFile));
    }

    public function testCreateConnectionReturnsPDOWithLazyFalse()
    {
        self::assertInstanceOf(\PDO::class, AbstractAdapter::createConnection('sqlite:'.self::$dbFile, ['lazy' => false]));
    }

    public function testLongKeyUpdateSurvivesSubNamespaceRecreation()
    {
        $pool = $this->createCachePool();
        $key = str_repeat('k', 250);
        $child = $pool->withSubNamespace('reports');
        $child->save($child->getItem($key)->set('old'));

        $pool->hasItem($key);
        $child = $pool->withSubNamespace('reports');
        $this->assertTrue($child->save($child->getItem($key)->set('new')));

        $this->assertSame('new', $this->createCachePool()->withSubNamespace('reports')->getItem($key)->get());
    }

    public function testLongKeysWithTheSameXxh128HashDoNotCollide()
    {
        $key1 = "\xb8\xfe\x6c\x39\1\0\0\0".str_repeat('-', 56)."\x7c\x01\x81\x2c\2\0\0\0".str_repeat('-', 184);
        $key2 = "\xb8\xfe\x6c\x39\2\0\0\0".str_repeat('-', 56)."\x7c\x01\x81\x2c\1\0\0\0".str_repeat('-', 184);
        $this->assertSame(hash('xxh128', $key1), hash('xxh128', $key2));

        $cache = $this->createCachePool();
        $cache->save($cache->getItem($key1)->set('value 1'));

        $this->assertFalse($cache->getItem($key2)->isHit());
    }

    public function testCleanupExpiredItems()
    {
        $pdo = new \PDO('sqlite:'.self::$dbFile);

        $getCacheItemCount = static fn () => (int) $pdo->query('SELECT COUNT(*) FROM cache_items')->fetch(\PDO::FETCH_COLUMN);

        $this->assertSame(0, $getCacheItemCount());

        $cache = $this->createCachePool();

        $item = $cache->getItem('some_nice_key');
        $item->expiresAfter(1);
        $item->set(1);

        $cache->save($item);
        $this->assertSame(1, $getCacheItemCount());

        sleep(2);

        $newItem = $cache->getItem($item->getKey());
        $this->assertFalse($newItem->isHit());
        $this->assertSame(0, $getCacheItemCount(), 'PDOAdapter must clean up expired items');
    }

    #[DataProvider('provideDsnSQLite')]
    public function testDsnWithSQLite(string $dsn, ?string $file = null)
    {
        try {
            $pool = new PdoAdapter($dsn);

            $item = $pool->getItem('key');
            $item->set('value');
            $this->assertTrue($pool->save($item));
        } finally {
            if (null !== $file) {
                @unlink($file);
            }
        }
    }

    public static function provideDsnSQLite()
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

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';

        try {
            $pool = new PdoAdapter($dsn);

            $item = $pool->getItem('key');
            $item->set('value');
            $this->assertTrue($pool->save($item));
        } finally {
            $pdo = new \PDO($dsn);
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testReconnectsAfterPostgreSQLEndedTheConnection()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);

        try {
            $cache = new PdoAdapter($dsn.';application_name=sf_pdo_adapter');
            $cache->get('foo', static fn () => 'bar');
            $this->assertTrue($pdo->query("SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE application_name = 'sf_pdo_adapter'")->fetchColumn());
            sleep(1);

            $this->assertTrue($cache->hasItem('foo'));
        } finally {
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

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

        try {
            $pool = new PdoAdapter($pdo);
            $pool->createTable();
            $pool->save($pool->getItem('key')->set('value'));

            $other = new \PDO($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $other->exec("SET statement_timeout = '1s'");
            $otherPool = new PdoAdapter($other);

            $pdo->beginTransaction();
            $this->assertTrue($pool->clear());
            $this->assertTrue($otherPool->hasItem('key'));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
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
        $pdo = new \PDO('mysql:host='.$host.';dbname=symfony_cache_test', $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

        try {
            $pdo->exec('CREATE TABLE orders (id INT PRIMARY KEY) ENGINE = InnoDB');
            $pool = new PdoAdapter($pdo);
            $pool->createTable();
            $pool->save($pool->getItem('key')->set('value'));

            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO orders VALUES (1)');
            $this->assertTrue($pool->clear());
            $this->assertFalse($pool->hasItem('key'));
            $this->assertTrue($pdo->inTransaction());
            $pdo->rollBack();

            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn());
            $this->assertTrue($pool->hasItem('key'));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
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

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);

        try {
            $pool = new PdoAdapter($dsn);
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

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testSaveCreatesTheTableInsidePostgreSQLTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new PdoAdapter($pdo);
            $item = $pool->getItem('key');

            $pdo->beginTransaction();
            $this->assertTrue($pool->save($item->set('value')));
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $pdo->commit();

            $this->assertSame('value', $pool->getItem('key')->get());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testFailedSaveDoesNotAbortPostgreSQLTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $other = new \PDO($dsn);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new PdoAdapter($pdo);
            $pool->createTable();
            $otherPool = new PdoAdapter($other);

            $other->beginTransaction();
            $this->assertTrue($otherPool->save($otherPool->getItem('key')->set('other')));

            $pdo->beginTransaction();
            $pdo->exec("SET LOCAL lock_timeout = '100ms'");
            $this->assertFalse($pool->save($pool->getItem('key')->set('value')));
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($other->inTransaction()) {
                $other->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    #[DataProvider('provideOperationsOnMissingTable')]
    public function testMissingTableDoesNotAbortPostgreSQLTransaction(\Closure $operation)
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new PdoAdapter($pdo);

            $pdo->beginTransaction();
            $operation($pool);
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $this->assertTrue($pool->save($pool->getItem('key')->set('value')));
            $pdo->commit();

            $this->assertSame('value', $pool->getItem('key')->get());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    public static function provideOperationsOnMissingTable(): iterable
    {
        yield 'getItem' => [static fn (PdoAdapter $pool) => $pool->getItem('key')];
        yield 'getItems' => [static fn (PdoAdapter $pool) => iterator_to_array($pool->getItems(['key1', 'key2']))];
        yield 'hasItem' => [static fn (PdoAdapter $pool) => $pool->hasItem('key')];
        yield 'deleteItem' => [static fn (PdoAdapter $pool) => $pool->deleteItem('key')];
        yield 'clear' => [static fn (PdoAdapter $pool) => $pool->clear()];
        yield 'clear prefix' => [static fn (PdoAdapter $pool) => $pool->clear('prefix')];
        yield 'prune' => [static fn (PdoAdapter $pool) => $pool->prune()];
    }

    #[RequiresPhp('>=8.5.0')]
    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testGetItemsWithLazyFetchingInsidePostgreSQLTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_PREFETCH, 0);
        $pdo->exec('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new PdoAdapter($pdo);
            $pool->save($pool->getItem('foo')->set('foo'));
            $pool->save($pool->getItem('bar')->set('bar'));

            $pdo->beginTransaction();
            $values = \array_map(static fn ($item) => $item->get(), iterator_to_array($pool->getItems(['foo', 'bar'])));
            $pdo->commit();

            $this->assertSame(['foo' => 'foo', 'bar' => 'bar'], $values);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testFailedDeleteOfExpiredItemDoesNotAbortPostgreSQLTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $dsn = 'pgsql:host='.$host.';user=postgres;password=password';
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $other = new \PDO($dsn);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS cache_items');

        try {
            $pool = new PdoAdapter($pdo);
            $pool->createTable();
            $pdo->exec("INSERT INTO cache_items (item_id, item_data, item_lifetime, item_time) VALUES ('key', 'value', 1, 0)");

            $other->beginTransaction();
            $other->exec("UPDATE cache_items SET item_time = 0 WHERE item_id = 'key'");

            $pdo->beginTransaction();
            $pdo->exec("SET LOCAL lock_timeout = '100ms'");
            $this->assertFalse($pool->getItem('key')->isHit());
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($other->inTransaction()) {
                $other->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items');
        }
    }

    #[DataProvider('provideOperationsOnLockedDatabase')]
    public function testLockedDatabaseIsReported(string $lock, \Closure $operation)
    {
        $pool = new PdoAdapter(new \PDO('sqlite:'.self::$dbFile, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 0]), 'ns');
        $other = new \PDO('sqlite:'.self::$dbFile);
        $other->exec('BEGIN '.$lock);

        try {
            $this->assertFalse($operation($pool));
        } finally {
            $other->exec('ROLLBACK');
        }
    }

    public static function provideOperationsOnLockedDatabase(): iterable
    {
        yield 'deleteItem' => ['IMMEDIATE', static fn (PdoAdapter $pool) => $pool->deleteItem('key')];
        yield 'deleteItems' => ['IMMEDIATE', static fn (PdoAdapter $pool) => $pool->deleteItems(['key1', 'key2'])];
        yield 'clear' => ['IMMEDIATE', static fn (PdoAdapter $pool) => $pool->clear()];
        yield 'prune' => ['IMMEDIATE', static fn (PdoAdapter $pool) => $pool->prune()];
        yield 'prune, locked for reading too' => ['EXCLUSIVE', static fn (PdoAdapter $pool) => $pool->prune()];
    }

    public function testMissingTableIsNotReported()
    {
        $pool = new PdoAdapter('sqlite::memory:');

        $this->assertTrue($pool->deleteItem('key'));
        $this->assertTrue($pool->clear());
        $this->assertTrue($pool->prune());
    }

    #[DataProvider('provideMissingTableErrors')]
    public function testMissingTableIsNotReportedOnExecution(string $driver, array $errorInfo)
    {
        $e = new \PDOException($errorInfo[2]);
        $e->errorInfo = $errorInfo;

        $stmt = $this->createStub(\PDOStatement::class);
        $stmt->method('execute')->willThrowException($e);

        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')->willReturnMap([[\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION], [\PDO::ATTR_DRIVER_NAME, $driver]]);
        $pdo->method('prepare')->willReturn($stmt);
        $pdo->method('exec')->willThrowException($e);

        $pool = new PdoAdapter($pdo);

        $this->assertTrue($pool->deleteItem('key'));
        $this->assertTrue($pool->clear());
        $this->assertTrue($pool->prune());
    }

    public static function provideMissingTableErrors(): iterable
    {
        yield 'mysql' => ['mysql', ['42S02', 1146, "Table 'db.cache_items' doesn't exist"]];
        yield 'oci' => ['oci', ['HY000', 942, 'OCIStmtExecute: ORA-00942: table or view does not exist']];
        yield 'pgsql' => ['pgsql', ['42P01', 7, 'ERROR:  relation "cache_items" does not exist']];
        yield 'sqlsrv' => ['sqlsrv', ['42S02', 208, "Invalid object name 'cache_items'."]];
        yield 'sqlsrv, TRUNCATE' => ['sqlsrv', ['42000', 4701, 'Cannot find the object "cache_items" because it does not exist or you do not have permissions.']];
    }

    public function testLifetimeIsNotAddedToTimeOnPostgreSQL()
    {
        $pdo = new class('sqlite::memory:') extends \PDO {
            public array $queries = [];

            public function getAttribute(int $attribute): mixed
            {
                return \PDO::ATTR_DRIVER_NAME === $attribute ? 'pgsql' : parent::getAttribute($attribute);
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->queries[] = $query;

                return parent::prepare($query, $options);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $pool = new PdoAdapter($pdo);
        $pool->createTable();
        $pool->save($pool->getItem('key')->set('value')->expiresAfter(1));

        sleep(2);
        $pdo->queries = [];

        $this->assertFalse($pool->hasItem('key'));
        $this->assertFalse($pool->getItem('key')->isHit());
        $this->assertTrue($pool->prune());

        $this->assertCount(4, $pdo->queries);
        foreach ($pdo->queries as $query) {
            $this->assertStringNotContainsString('item_lifetime + item_time', $query);
        }
    }

    public function testOptionsAreNotExposedInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            new PdoAdapter('mysql://localhost/db', '', 0, ['db_password' => 's3cr3t']);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    protected function isPruned(PdoAdapter $cache, string $name): bool
    {
        $o = new \ReflectionObject($cache);

        $getPdoConn = $o->getMethod('getConnection');

        /** @var \PDOStatement $select */
        $select = $getPdoConn->invoke($cache)->prepare('SELECT 1 FROM cache_items WHERE item_id LIKE :id');
        $select->bindValue(':id', \sprintf('%%%s', $name));
        $select->execute();

        return 1 !== (int) $select->fetch(\PDO::FETCH_COLUMN);
    }
}
