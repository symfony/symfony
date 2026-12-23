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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockExpiredException;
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

    public function testDestinationRejectsAnOlderResultAfterTakeover(): void
    {
        $this->db->exec('CREATE TABLE result (generation BIGINT, payload TEXT)');
        $this->db->exec("INSERT INTO result VALUES (0, '')");
        $first = new PostgreSqlFencingStore($this->db);
        $second = new PostgreSqlFencingStore($this->other);
        $a = $first->tryAcquire('result', 30);
        self::assertSame('1', $a->token);
        self::assertNull($second->tryAcquire('result', 30));

        $this->db->exec("UPDATE lock_generations SET expires_at = '-infinity'");
        $b = $second->tryAcquire('result', 30);
        self::assertSame('2', $b->token);
        $a->release();
        $b->refresh();
        self::assertNull($first->tryAcquire('result', 30));

        $sql = 'UPDATE result SET generation = ?, payload = ? WHERE generation < ?';
        $write = $this->other->prepare($sql);
        $write->execute([$b->token, 'new', $b->token]);
        self::assertSame(1, $write->rowCount());
        $write = $this->db->prepare($sql);
        $write->execute([$a->token, 'old', $a->token]);
        self::assertSame(0, $write->rowCount());
        self::assertSame('new', $this->db->query('SELECT payload FROM result')->fetchColumn());

        $b->release();
        self::assertSame('3', $first->tryAcquire('result', 30)->token);
    }

    public function testTokensAreScopedToOneResourceAndPreserveBigIntegers(): void
    {
        $store = new PostgreSqlFencingStore($this->db);
        $store->tryAcquire('a', 30)->release();
        $this->db->exec('UPDATE lock_generations SET generation = 9007199254740992');

        self::assertSame('9007199254740993', $store->tryAcquire('a', 30)->token);
        self::assertSame('1', $store->tryAcquire('b', 30)->token);
    }

    public function testRefreshCannotReviveAnExpiredLease(): void
    {
        $lock = (new PostgreSqlFencingStore($this->db))->tryAcquire('result', 30);
        $this->db->exec("UPDATE lock_generations SET expires_at = '-infinity'");

        $this->expectException(LockExpiredException::class);
        $lock->refresh();
    }

    public function testCannotPublishAnUncommittedToken(): void
    {
        $store = new PostgreSqlFencingStore($this->db);
        $this->db->beginTransaction();

        try {
            $this->expectException(\LogicException::class);
            $store->tryAcquire('result', 30);
        } finally {
            $this->db->rollBack();
        }
    }

    public function testRequiresPositiveLifetime(): void
    {
        $this->expectException(InvalidTtlException::class);
        (new PostgreSqlFencingStore($this->db))->tryAcquire('result', 0);
    }
}
