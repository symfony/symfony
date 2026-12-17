<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Storage\Handler;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

#[RequiresPhpExtension('pdo_sqlite')]
#[Group('time-sensitive')]
class PdoSessionHandlerTest extends TestCase
{
    private ?string $dbFile = null;

    protected function tearDown(): void
    {
        // make sure the temporary database file is deleted when it has been created (even when a test fails)
        if ($this->dbFile) {
            @unlink($this->dbFile);
        }
    }

    protected function getPersistentSqliteDsn()
    {
        $this->dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_sessions');

        return 'sqlite:'.$this->dbFile;
    }

    protected function getMemorySqlitePdo()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $storage = new PdoSessionHandler($pdo);
        $storage->createTable();

        return $pdo;
    }

    public function testWrongPdoErrMode()
    {
        $this->expectException(\InvalidArgumentException::class);
        $pdo = $this->getMemorySqlitePdo();
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        new PdoSessionHandler($pdo);
    }

    public function testCannotBeSerialized()
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot serialize '.PdoSessionHandler::class);

        serialize(new PdoSessionHandler('sqlite::memory:'));
    }

    public function testCannotBeUnserialized()
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot unserialize '.PdoSessionHandler::class);

        (new PdoSessionHandler('sqlite::memory:'))->__unserialize([]);
    }

    public function testInexistentTable()
    {
        $this->expectException(\RuntimeException::class);
        $storage = new PdoSessionHandler($this->getMemorySqlitePdo(), ['db_table' => 'inexistent_table']);
        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();
    }

    public function testCreateTableTwice()
    {
        $this->expectException(\RuntimeException::class);
        $storage = new PdoSessionHandler($this->getMemorySqlitePdo());
        $storage->createTable();
    }

    public function testWithLazyDsnConnection()
    {
        $dsn = $this->getPersistentSqliteDsn();

        $storage = new PdoSessionHandler($dsn);
        $storage->createTable();
        $storage->open('', 'sid');
        $data = $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();
        $this->assertSame('', $data, 'New session returns empty string data');

        $storage->open('', 'sid');
        $data = $storage->read('id');
        $storage->close();
        $this->assertSame('data', $data, 'Written value can be read back correctly');
    }

    public function testWithLazySavePathConnection()
    {
        $dsn = $this->getPersistentSqliteDsn();

        // Open is called with what ini_set('session.save_path', $dsn) would mean
        $storage = new PdoSessionHandler(null);
        $storage->open($dsn, 'sid');
        $storage->createTable();
        $data = $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();
        $this->assertSame('', $data, 'New session returns empty string data');

        $storage->open($dsn, 'sid');
        $data = $storage->read('id');
        $storage->close();
        $this->assertSame('data', $data, 'Written value can be read back correctly');
    }

    public function testReadWriteReadWithNullByte()
    {
        $sessionData = 'da'."\0".'ta';

        $storage = new PdoSessionHandler($this->getMemorySqlitePdo());
        $storage->open('', 'sid');
        $readData = $storage->read('id');
        $storage->write('id', $sessionData);
        $storage->close();
        $this->assertSame('', $readData, 'New session returns empty string data');

        $storage->open('', 'sid');
        $readData = $storage->read('id');
        $storage->close();
        $this->assertSame($sessionData, $readData, 'Written value can be read back correctly');
    }

    public function testReadConvertsStreamToString()
    {
        $pdo = new MockPdo('pgsql');
        $pdo->prepareResult = $this->createMock(\PDOStatement::class);

        $content = 'foobar';
        $stream = $this->createStream($content);

        $pdo->prepareResult->expects($this->once())->method('fetchAll')
            ->willReturn([[$stream, time() + 42]]);

        $storage = new PdoSessionHandler($pdo);
        $result = $storage->read('foo');

        $this->assertSame($content, $result);
    }

    public function testReadLockedConvertsStreamToString()
    {
        if (filter_var(\ini_get('session.use_strict_mode'), \FILTER_VALIDATE_BOOL)) {
            $this->markTestSkipped('Strict mode needs no locking for new sessions.');
        }

        $pdo = new MockPdo('pgsql');
        $selectStmt = $this->createMock(\PDOStatement::class);
        $insertStmt = $this->createMock(\PDOStatement::class);

        $pdo->prepareResult = static fn ($statement) => str_starts_with($statement, 'INSERT') ? $insertStmt : $selectStmt;

        $content = 'foobar';
        $stream = $this->createStream($content);
        $exception = null;

        $selectStmt->expects($this->atLeast(2))->method('fetchAll')
            ->willReturnCallback(static function () use (&$exception, $stream) {
                return $exception ? [[$stream, time() + 42]] : [];
            });

        $insertStmt->expects($this->once())->method('execute')
            ->willReturnCallback(static function () use (&$exception) {
                throw $exception = new \PDOException('', '23');
            });

        $storage = new PdoSessionHandler($pdo);
        $result = $storage->read('foo');

        $this->assertSame($content, $result);
    }

    public function testReadingRequiresExactlySameId()
    {
        $storage = new PdoSessionHandler($this->getMemorySqlitePdo());
        $storage->open('', 'sid');
        $storage->write('id', 'data');
        $storage->write('test', 'data');
        $storage->write('space ', 'data');
        $storage->close();

        $storage->open('', 'sid');
        $readDataCaseSensitive = $storage->read('ID');
        $readDataNoCharFolding = $storage->read('tést');
        $readDataKeepSpace = $storage->read('space ');
        $readDataExtraSpace = $storage->read('space  ');
        $storage->close();

        $this->assertSame('', $readDataCaseSensitive, 'Retrieval by ID should be case-sensitive (collation setting)');
        $this->assertSame('', $readDataNoCharFolding, 'Retrieval by ID should not do character folding (collation setting)');
        $this->assertSame('data', $readDataKeepSpace, 'Retrieval by ID requires spaces as-is');
        $this->assertSame('', $readDataExtraSpace, 'Retrieval by ID requires spaces as-is');
    }

    /**
     * Simulates session_regenerate_id(true) which will require an INSERT or UPDATE (replace).
     */
    public function testWriteDifferentSessionIdThanRead()
    {
        $storage = new PdoSessionHandler($this->getMemorySqlitePdo());
        $storage->open('', 'sid');
        $storage->read('id');
        $storage->destroy('id');
        $storage->write('new_id', 'data_of_new_session_id');
        $storage->close();

        $storage->open('', 'sid');
        $data = $storage->read('new_id');
        $storage->close();

        $this->assertSame('data_of_new_session_id', $data, 'Data of regenerated session id is available');
    }

    public function testWrongUsageStillWorks()
    {
        // wrong method sequence that should no happen, but still works
        $storage = new PdoSessionHandler($this->getMemorySqlitePdo());
        $storage->open('', 'sid');
        $storage->write('id', 'data');
        $storage->write('other_id', 'other_data');
        $storage->destroy('inexistent');
        $storage->open('', 'sid');
        $data = $storage->read('id');
        $otherData = $storage->read('other_id');
        $storage->close();

        $this->assertSame('data', $data);
        $this->assertSame('other_data', $otherData);
    }

    #[DataProvider('provideLockModes')]
    public function testWriteSessionThatWasRead(int $lockMode)
    {
        $pdo = $this->getMemorySqlitePdo();
        $storage = new PdoSessionHandler($pdo, ['lock_mode' => $lockMode]);
        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();

        $storage->open('', 'sid');
        $this->assertSame('data', $storage->read('id'));
        $this->assertTrue($storage->write('id', 'new data'));
        $storage->close();

        $storage->open('', 'sid');
        $this->assertSame('new data', $storage->read('id'));
        $storage->close();
    }

    #[DataProvider('provideLockModes')]
    public function testWriteDoesNotRecreateSessionDestroyedSinceRead(int $lockMode)
    {
        $pdo = $this->getMemorySqlitePdo();
        $storage = new PdoSessionHandler($pdo, ['lock_mode' => $lockMode]);
        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();

        $storage->open('', 'sid');
        $this->assertSame('data', $storage->read('id'));
        $pdo->exec('DELETE FROM sessions');
        $this->assertTrue($storage->write('id', 'new data'));
        $storage->close();

        $this->assertEquals(0, $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
    }

    public static function provideLockModes(): iterable
    {
        yield [PdoSessionHandler::LOCK_NONE];
        yield [PdoSessionHandler::LOCK_TRANSACTIONAL];
    }

    public function testSessionDestroy()
    {
        $pdo = $this->getMemorySqlitePdo();
        $storage = new PdoSessionHandler($pdo);

        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();
        $this->assertEquals(1, $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());

        $storage->open('', 'sid');
        $storage->read('id');
        $storage->destroy('id');
        $storage->close();
        $this->assertEquals(0, $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());

        $storage->open('', 'sid');
        $data = $storage->read('id');
        $storage->close();
        $this->assertSame('', $data, 'Destroyed session returns empty string');
    }

    public function testUpdateTimestampWithEmptyDataDoesNotReviveExpiredSession()
    {
        $pdo = $this->getMemorySqlitePdo();
        $storage = new PdoSessionHandler($pdo);

        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();
        $pdo->exec('UPDATE sessions SET sess_lifetime = '.(time() - 1));

        $storage->open('', 'sid');
        $this->assertSame('', $storage->read('id'), 'Expired session returns empty string');
        $this->assertTrue($storage->updateTimestamp('id', ''));
        $storage->close();

        $storage->open('', 'sid');
        $data = $storage->read('id');
        $storage->close();
        $this->assertSame('', $data, 'Expired session is not revived by updateTimestamp()');
    }

    #[RunInSeparateProcess]
    public function testSessionGC()
    {
        $previousLifeTime = ini_set('session.gc_maxlifetime', 1000);
        $pdo = $this->getMemorySqlitePdo();
        $storage = new PdoSessionHandler($pdo);

        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'data');
        $storage->close();

        $storage->open('', 'sid');
        $storage->read('gc_id');
        ini_set('session.gc_maxlifetime', -1); // test that you can set lifetime of a session after it has been read
        $storage->write('gc_id', 'data');
        $storage->close();
        $this->assertEquals(2, $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn(), 'No session pruned because gc not called');

        $storage->open('', 'sid');
        $data = $storage->read('gc_id');
        $storage->gc(-1);
        $storage->close();

        ini_set('session.gc_maxlifetime', $previousLifeTime);

        $this->assertSame('', $data, 'Session already considered garbage, so not returning data even if it is not pruned yet');
        $this->assertEquals(1, $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn(), 'Expired session is pruned');
    }

    public function testGetConnection()
    {
        $storage = new PdoSessionHandler($this->getMemorySqlitePdo());

        $method = new \ReflectionMethod($storage, 'getConnection');

        $this->assertInstanceOf(\PDO::class, $method->invoke($storage));
    }

    public function testGetConnectionConnectsIfNeeded()
    {
        $storage = new PdoSessionHandler('sqlite::memory:');

        $method = new \ReflectionMethod($storage, 'getConnection');

        $this->assertInstanceOf(\PDO::class, $method->invoke($storage));
    }

    #[DataProvider('provideUrlDsnPairs')]
    public function testUrlDsn($url, $expectedDsn, $expectedUser = null, $expectedPassword = null)
    {
        $storage = new PdoSessionHandler($url);
        $reflection = new \ReflectionClass(PdoSessionHandler::class);

        foreach (['dsn' => $expectedDsn, 'username' => $expectedUser, 'password' => $expectedPassword] as $property => $expectedValue) {
            if (!isset($expectedValue)) {
                continue;
            }
            $property = $reflection->getProperty($property);
            $this->assertSame($expectedValue, $property->getValue($storage));
        }
    }

    public function testConfigureSchemaDifferentDatabase()
    {
        $pdoSessionHandler = new PdoSessionHandler($this->getMemorySqlitePdo());
        $schema = $pdoSessionHandler->configureSchema(new Schema(), static fn () => false);
        $this->assertFalse($schema->hasTable('sessions'));
    }

    public function testConfigureSchemaSameDatabase()
    {
        $pdoSessionHandler = new PdoSessionHandler($this->getMemorySqlitePdo());
        $schema = $pdoSessionHandler->configureSchema(new Schema(), static fn () => true);
        $this->assertTrue($schema->hasTable('sessions'));
    }

    public function testConfigureSchemaTableExistsPdo()
    {
        if (method_exists(Schema::class, 'edit')) {
            $schema = (new Schema())->edit()->addTable(new \Doctrine\DBAL\Schema\Table('sessions'))->create();
        } else {
            $schema = new Schema();
            $schema->createTable('sessions');
        }

        $pdoSessionHandler = new PdoSessionHandler($this->getMemorySqlitePdo());
        $schema = $pdoSessionHandler->configureSchema($schema, static fn () => true);
        $table = $schema->getTable('sessions');
        $this->assertSame([], $table->getColumns(), 'The table was not overwritten');
    }

    #[DataProvider('provideCreateTableLifetimeAndTimeColumns')]
    public function testCreateTableUses64BitLifetimeAndTimeColumns(string $driver, string $columns)
    {
        $queries = [];
        $pdo = $this->createDriverStub($driver);
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$queries) {
            $queries[] = $sql;

            return 0;
        });

        (new PdoSessionHandler($pdo))->createTable();

        $this->assertCount(2, $queries);
        $this->assertStringContainsString($columns, $queries[0]);
    }

    public static function provideCreateTableLifetimeAndTimeColumns(): iterable
    {
        yield 'MySQL' => ['mysql', 'sess_lifetime BIGINT UNSIGNED NOT NULL, sess_time BIGINT UNSIGNED NOT NULL'];
        yield 'PostgreSQL' => ['pgsql', 'sess_lifetime BIGINT NOT NULL, sess_time BIGINT NOT NULL'];
        yield 'SQL Server' => ['sqlsrv', 'sess_lifetime BIGINT NOT NULL, sess_time BIGINT NOT NULL'];
        yield 'Oracle' => ['oci', 'sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL'];
        yield 'SQLite' => ['sqlite', 'sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL'];
    }

    /**
     * @param class-string<AbstractPlatform> $platform
     */
    #[DataProvider('provideConfigureSchemaLifetimeAndTimeColumns')]
    public function testConfigureSchemaUses64BitLifetimeAndTimeColumns(string $driver, string $platform, string $columns)
    {
        $schema = (new PdoSessionHandler($this->createDriverStub($driver)))->configureSchema(new Schema());
        $queries = $schema->toSql(new $platform());

        $this->assertStringContainsString($columns, $queries[0]);
    }

    public static function provideConfigureSchemaLifetimeAndTimeColumns(): iterable
    {
        yield 'MySQL' => ['mysql', MySQLPlatform::class, 'sess_lifetime BIGINT UNSIGNED NOT NULL, sess_time BIGINT UNSIGNED NOT NULL'];
        yield 'PostgreSQL' => ['pgsql', PostgreSQLPlatform::class, 'sess_lifetime BIGINT NOT NULL, sess_time BIGINT NOT NULL'];
        yield 'SQL Server' => ['sqlsrv', SQLServerPlatform::class, 'sess_lifetime BIGINT NOT NULL, sess_time BIGINT NOT NULL'];
        yield 'Oracle' => ['oci', OraclePlatform::class, 'sess_lifetime NUMBER(10) NOT NULL, sess_time NUMBER(10) NOT NULL'];
        yield 'SQLite' => ['sqlite', SQLitePlatform::class, 'sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL'];
    }

    public static function provideUrlDsnPairs()
    {
        yield ['mysql://localhost/test', 'mysql:host=localhost;dbname=test;'];
        yield ['mysql://localhost/test?charset=utf8mb4', 'mysql:charset=utf8mb4;host=localhost;dbname=test;'];
        yield ['mysql://localhost/test?unix_socket=socket.sock&charset=utf8mb4', 'mysql:charset=utf8mb4;unix_socket=socket.sock;dbname=test;'];
        yield ['mysql://localhost:56/test', 'mysql:host=localhost;port=56;dbname=test;'];
        yield ['mysql2://root:pwd@localhost/test', 'mysql:host=localhost;dbname=test;', 'root', 'pwd'];
        yield ['postgres://localhost/test', 'pgsql:host=localhost;dbname=test;'];
        yield ['postgresql://localhost:5634/test', 'pgsql:host=localhost;port=5634;dbname=test;'];
        yield ['postgres://root:pwd@localhost/test', 'pgsql:host=localhost;dbname=test;', 'root', 'pwd'];
        yield ['postgresql://localhost/test?serverVersion=16&charset=utf8&sslmode=verify-full&sslrootcert=/ca.pem', 'pgsql:host=localhost;dbname=test;sslmode=verify-full;sslrootcert=/ca.pem;'];
        yield ['pgsql://localhost/test?sslmode=require&sslcert=/cert.pem&sslkey=/key.pem&sslcrl=/crl.pem&gssencmode=disable', 'pgsql:host=localhost;dbname=test;sslmode=require;sslcert=/cert.pem;sslkey=/key.pem;sslcrl=/crl.pem;gssencmode=disable;'];
        yield ['mysql://localhost/test?sslmode=require', 'mysql:host=localhost;dbname=test;'];
        yield 'sqlite relative path' => ['sqlite://localhost/tmp/test', 'sqlite:tmp/test'];
        yield 'sqlite absolute path' => ['sqlite://localhost//tmp/test', 'sqlite:/tmp/test'];
        yield 'sqlite relative path without host' => ['sqlite:///tmp/test', 'sqlite:tmp/test'];
        yield 'sqlite absolute path without host' => ['sqlite3:////tmp/test', 'sqlite:/tmp/test'];
        yield ['sqlite://localhost/:memory:', 'sqlite::memory:'];
        yield ['mssql://localhost/test', 'sqlsrv:server=localhost;Database=test'];
        yield ['mssql://localhost:56/test', 'sqlsrv:server=localhost,56;Database=test'];
    }

    public function testTtl()
    {
        foreach ([60, static fn () => 60] as $ttl) {
            $pdo = $this->getMemorySqlitePdo();
            $storage = new PdoSessionHandler($pdo, ['ttl' => $ttl]);

            $storage->open('', 'sid');
            $storage->read('id');
            $storage->write('id', 'data');
            $storage->close();

            $this->assertEqualsWithDelta(time() + 60, $pdo->query('SELECT sess_lifetime FROM sessions')->fetchColumn(), 5);
        }
    }

    public function testSqlsrvDataBindingUsesStream()
    {
        $pdo = new MockPdo('sqlsrv', null, '10');
        $boundData = [];

        $mergeStmt = $this->createStub(\PDOStatement::class);
        $selectStmt = $this->createStub(\PDOStatement::class);
        $selectStmt->method('fetchAll')->willReturn([]);

        $mergeStmt->method('bindParam')
            ->willReturnCallback(static function ($param, $data, $type = null) use (&$boundData) {
                $boundData[$param] = ['data' => $data, 'type' => $type];

                return true;
            });

        $mergeStmt->method('bindValue')->willReturn(true);
        $mergeStmt->method('execute')->willReturn(true);

        $pdo->prepareResult = static fn ($statement) => str_starts_with($statement, 'MERGE') ? $mergeStmt : $selectStmt;

        $storage = new PdoSessionHandler($pdo, ['lock_mode' => PdoSessionHandler::LOCK_NONE]);
        $storage->open('', 'sid');
        $storage->read('id');
        $storage->write('id', 'test_data');
        $storage->close();

        $this->assertArrayHasKey(3, $boundData);
        $this->assertIsResource($boundData[3]['data']);
        $this->assertSame(\PDO::PARAM_LOB, $boundData[3]['type']);
        rewind($boundData[3]['data']);
        $this->assertSame('test_data', stream_get_contents($boundData[3]['data']));

        $this->assertArrayHasKey(6, $boundData);
        $this->assertIsResource($boundData[6]['data']);
        $this->assertSame(\PDO::PARAM_LOB, $boundData[6]['type']);
        rewind($boundData[6]['data']);
        $this->assertSame('test_data', stream_get_contents($boundData[6]['data']));
    }

    public function testClear()
    {
        $pdo = $this->getMemorySqlitePdo();
        $storage = new PdoSessionHandler($pdo);

        $storage->open('', 'sid');
        $storage->write('id1', 'data1');
        $storage->write('id2', 'data2');
        $storage->close();

        $countBefore = (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
        $this->assertSame(2, $countBefore);

        $storage->clear();

        $countAfter = (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
        $this->assertSame(0, $countAfter);
    }

    /**
     * @return resource
     */
    private function createStream($content)
    {
        $stream = tmpfile();
        fwrite($stream, $content);
        fseek($stream, 0);

        return $stream;
    }

    private function createDriverStub(string $driver): Stub&\PDO
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')
            ->willReturnMap([
                [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
                [\PDO::ATTR_DRIVER_NAME, $driver],
            ]);

        return $pdo;
    }
}

class MockPdo extends \PDO
{
    public \Closure|\PDOStatement|false $prepareResult;
    private readonly ?string $driverName;
    private readonly bool|int $errorMode;
    private readonly ?string $serverVersion;

    public function __construct(?string $driverName = null, ?int $errorMode = null, ?string $serverVersion = null)
    {
        $this->driverName = $driverName;
        $this->errorMode = null !== $errorMode ?: \PDO::ERRMODE_EXCEPTION;
        $this->serverVersion = $serverVersion;
    }

    public function getAttribute($attribute): mixed
    {
        if (\PDO::ATTR_ERRMODE === $attribute) {
            return $this->errorMode;
        }

        if (\PDO::ATTR_DRIVER_NAME === $attribute) {
            return $this->driverName;
        }

        if (\PDO::ATTR_SERVER_VERSION === $attribute) {
            return $this->serverVersion;
        }

        return parent::getAttribute($attribute);
    }

    public function prepare($statement, $driverOptions = []): \PDOStatement|false
    {
        return \is_callable($this->prepareResult)
            ? ($this->prepareResult)($statement, $driverOptions)
            : $this->prepareResult;
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }
}
