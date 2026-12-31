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

use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PostgreSqlFencingStore;

#[RequiresPhpExtension('pdo_pgsql')]
#[Group('integration')]
class PostgreSqlFencingStoreTest extends TestCase
{
    private \PDO $db;
    private \PDO $other;
    private string $schema;

    protected function setUp(): void
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $this->db = new \PDO('pgsql:host='.$host, 'postgres', 'password');
        $this->other = new \PDO('pgsql:host='.$host, 'postgres', 'password');
        $this->schema = 'fencing_'.bin2hex(random_bytes(8));
        $this->db->exec('CREATE SCHEMA '.$this->schema);
        $this->db->exec('SET search_path TO '.$this->schema);
        $this->other->exec('SET search_path TO '.$this->schema);
        (new PostgreSqlFencingStore($this->db))->createTable();
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->db->exec('DROP SCHEMA '.$this->schema.' CASCADE');
        }
    }

    public function testMissingTableIsCreated()
    {
        $this->db->exec('DROP TABLE lock_generations');
        $store = new PostgreSqlFencingStore($this->db);
        $key = new Key('result');
        self::assertNull(PostgreSqlFencingStore::getToken($key));
        $store->save($key);
        self::assertTrue($store->exists($key));
        self::assertSame('1', PostgreSqlFencingStore::getToken($key));
    }

    public function testDestinationRejectsAnOlderResultAfterTakeover()
    {
        $this->db->exec('CREATE TABLE result (generation BIGINT, payload TEXT)');
        $this->db->exec("INSERT INTO result VALUES (0, '')");
        $first = new LockFactory(new PostgreSqlFencingStore($this->db));
        $second = new LockFactory(new PostgreSqlFencingStore($this->other));
        $a = $first->createLockFromKey($keyA = new Key('result'), 30);
        $b = $second->createLockFromKey($keyB = new Key('result'), 30);
        self::assertTrue($a->acquire());
        self::assertSame('1', $tokenA = PostgreSqlFencingStore::getToken($keyA));
        self::assertFalse($b->acquire());
        self::assertNull(PostgreSqlFencingStore::getToken($keyB));

        $this->db->exec("UPDATE lock_generations SET expires_at = '-infinity'");
        self::assertTrue($b->acquire());
        self::assertSame('2', $tokenB = PostgreSqlFencingStore::getToken($keyB));
        self::assertFalse($a->isAcquired());
        $a->release();
        $b->refresh();
        self::assertFalse($a->acquire());

        $sql = 'UPDATE result SET generation = ?, payload = ? WHERE generation < ?';
        $write = $this->other->prepare($sql);
        $write->execute([$tokenB, 'new', $tokenB]);
        self::assertSame(1, $write->rowCount());
        $write = $this->db->prepare($sql);
        $write->execute([$tokenA, 'old', $tokenA]);
        self::assertSame(0, $write->rowCount());
        self::assertSame('new', $this->db->query('SELECT payload FROM result')->fetchColumn());

        $b->release();
        self::assertTrue($a->acquire());
        self::assertSame('3', PostgreSqlFencingStore::getToken($keyA));
    }

    public function testReacquisitionAndAutoRelease()
    {
        $factory = new LockFactory(new PostgreSqlFencingStore($this->db));
        $lock = $factory->createLockFromKey($key = new Key('result'));
        self::assertTrue($lock->acquire());
        $lock->refresh();
        self::assertTrue($lock->acquire());
        self::assertSame('1', PostgreSqlFencingStore::getToken($key));
        unset($lock);
        self::assertNull(PostgreSqlFencingStore::getToken($key));

        $lock = $factory->createLockFromKey($key);
        self::assertTrue($lock->acquire());
        self::assertSame('2', PostgreSqlFencingStore::getToken($key));
    }

    public function testTokensAreScopedToOneResourceAndPreserveBigIntegers()
    {
        $store = new PostgreSqlFencingStore($this->db);
        $store->save($a = new Key('a'));
        $store->delete($a);
        $this->db->exec('UPDATE lock_generations SET generation = 9007199254740992');
        $store->save($a);
        $store->save($b = new Key('b'));

        self::assertSame('9007199254740993', PostgreSqlFencingStore::getToken($a));
        self::assertSame('1', PostgreSqlFencingStore::getToken($b));
    }

    public function testCannotRefreshAnExpiredLease()
    {
        $store = new PostgreSqlFencingStore($this->db);
        $store->save($key = new Key('result'));
        $this->db->exec("UPDATE lock_generations SET expires_at = '-infinity'");

        $this->expectException(LockConflictedException::class);
        $store->putOffExpiration($key, 30);
    }

    public function testExpiredKeyGetsANewGeneration()
    {
        $store = new PostgreSqlFencingStore($this->db);
        $store->save($key = new Key('result'));
        $old = unserialize(serialize($key));
        $this->db->exec("UPDATE lock_generations SET expires_at = '-infinity'");
        $store->save($key);
        self::assertSame('2', PostgreSqlFencingStore::getToken($key));
        $store->delete($old);
        self::assertTrue($store->exists($key));
    }

    public function testDbalConnection()
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => getenv('POSTGRES_HOST'), 'user' => 'postgres', 'password' => 'password', 'dbname' => 'postgres']);
        $connection->executeStatement('SET search_path TO '.$this->schema);
        $this->db->exec('DROP TABLE lock_generations');
        $store = new PostgreSqlFencingStore($connection);
        $store->save($key = new Key('result'));
        self::assertTrue($store->exists($key));
        self::assertSame('1', PostgreSqlFencingStore::getToken($key));
        $store->delete($key);
        $connection->beginTransaction();

        try {
            $this->expectException(\LogicException::class);
            $store->save($key);
        } finally {
            $connection->rollBack();
        }
    }

    public function testLockIsHeldOnThePrimaryServer()
    {
        $params = ['host' => getenv('POSTGRES_HOST'), 'user' => 'postgres', 'password' => 'password', 'dbname' => 'postgres'];
        $connection = DriverManager::getConnection([
            'wrapperClass' => PrimaryReadReplicaConnection::class,
            'driver' => 'pdo_pgsql',
            'primary' => $params,
            'replica' => [$params],
            'keepReplica' => true,
        ]);
        $connection->executeStatement('SET search_path TO '.$this->schema);
        $connection->ensureConnectedToReplica();
        $connection->executeQuery('SET default_transaction_read_only = on');

        $store = new PostgreSqlFencingStore($connection);
        $store->save($key = new Key('result'));
        self::assertTrue($connection->isConnectedToPrimary());

        $connection->ensureConnectedToReplica();
        self::assertTrue($store->exists($key));
        self::assertTrue($connection->isConnectedToPrimary());
    }

    public function testCannotPublishAnUncommittedToken()
    {
        $store = new PostgreSqlFencingStore($this->db);
        $this->db->beginTransaction();

        try {
            $this->expectException(\LogicException::class);
            $store->save(new Key('result'));
        } finally {
            $this->db->rollBack();
        }
    }

    public function testRequiresPositiveLifetime()
    {
        $this->expectException(InvalidTtlException::class);
        (new PostgreSqlFencingStore($this->db))->putOffExpiration(new Key('result'), 0);
    }
}
