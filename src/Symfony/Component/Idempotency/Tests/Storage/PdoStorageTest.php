<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Tests\Storage;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Idempotency\Exception\OutcomePersistenceException;
use Symfony\Component\Idempotency\Idempotency;
use Symfony\Component\Idempotency\IdempotencyKey;
use Symfony\Component\Idempotency\IdempotencyState;
use Symfony\Component\Idempotency\Storage\PdoStorage;
use Symfony\Component\Idempotency\Storage\Record;
use Symfony\Component\Idempotency\Storage\StorageInterface;
use Symfony\Component\Idempotency\Tests\IdempotencyTest;

#[RequiresPhpExtension('pdo_sqlite')]
class PdoStorageTest extends IdempotencyTest
{
    protected function createStorage(): StorageInterface
    {
        $storage = new PdoStorage(new \PDO('sqlite::memory:'));
        $storage->setup();

        return $storage;
    }

    public function testRacingWritersCannotReplaceAnExistingClaimOrCompletedResult()
    {
        $file = tempnam(sys_get_temp_dir(), 'idempotency');
        try {
            $one = new PdoStorage(new \PDO('sqlite:'.$file));
            $one->setup();
            $two = new PdoStorage(new \PDO('sqlite:'.$file));
            $claim = new Record('v1', null, IdempotencyState::InProgress, 10);
            $result = new Record('v2', null, IdempotencyState::Completed, 20, '42');
            $this->assertNull($two->read('key'));
            $this->assertTrue($one->compareAndSwap('key', null, $claim));
            $this->assertFalse($two->compareAndSwap('key', null, $claim));
            $this->assertTrue($one->compareAndSwap('key', 'v1', $result));
            $this->assertFalse($two->compareAndSwap('key', 'v1', $claim));
            $this->assertEquals($result, $two->read('key'));
        } finally {
            unset($one, $two);
            unlink($file);
        }
    }

    public function testUncommittedClaimCannotAuthorizeExecution()
    {
        $storage = new PdoStorage($db = new \PDO('sqlite::memory:'));
        $storage->setup();
        $db->beginTransaction();

        $this->expectException(\LogicException::class);
        (new Idempotency($storage))->execute(new IdempotencyKey('tenant', 'order'), static fn () => self::fail());
    }

    public function testStorageFailureAfterExecutionDoesNotReleaseTheKey()
    {
        $storage = new PdoStorage($db = new \PDO('sqlite::memory:'));
        $storage->setup();
        $key = new IdempotencyKey('tenant', 'order');
        $guard = new Idempotency($storage);
        try {
            $guard->execute($key, static function () use ($db) {
                $db->exec('PRAGMA query_only = ON');

                return 42;
            });
            $this->fail();
        } catch (OutcomePersistenceException $e) {
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
        $this->assertSame(IdempotencyState::InProgress, $storage->read($key->id)->state);
    }
}
