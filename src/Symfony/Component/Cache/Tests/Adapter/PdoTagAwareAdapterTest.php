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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\PdoTagAwareAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

#[RequiresPhpExtension('pdo_sqlite')]
#[Group('time-sensitive')]
class PdoTagAwareAdapterTest extends AbstractPdoAdapterTestCase
{
    use TagAwareTestTrait;

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new PdoTagAwareAdapter('sqlite:'.self::$dbFile, 'ns', $defaultLifetime);
    }

    public function testDeletedItemIsNotInvalidatedByItsFormerTags()
    {
        $pool = $this->createCachePool();
        $pool->save($pool->getItem('deleted_item')->set('foo')->tag('former_tag'));
        $pool->deleteItem('deleted_item');

        $pool->save($pool->getItem('deleted_item')->set('bar'));
        $pool->invalidateTags(['former_tag']);

        $this->assertTrue($pool->getItem('deleted_item')->isHit());
    }

    public function testClearedItemIsNotInvalidatedByItsFormerTags()
    {
        $pool = $this->createCachePool();
        $pool->save($pool->getItem('cleared_item')->set('foo')->tag('former_tag'));
        $otherPool = new PdoTagAwareAdapter('sqlite:'.self::$dbFile, 'other');
        $otherPool->save($otherPool->getItem('kept_item')->set('foo')->tag('kept_tag'));
        $pool->clear();

        $pool->save($pool->getItem('cleared_item')->set('bar'));
        $pool->invalidateTags(['former_tag']);

        $this->assertTrue($pool->getItem('cleared_item')->isHit());

        $otherPool->invalidateTags(['kept_tag']);

        $this->assertFalse($otherPool->getItem('kept_item')->isHit());
    }

    public function testInvalidatedTagDoesNotDeleteItemSavedAgainWithoutIt()
    {
        $pool = $this->createCachePool();
        $pool->save($pool->getItem('invalidated_item')->set('foo')->tag('invalidated_tag'));
        $pool->invalidateTags(['invalidated_tag']);

        $pool->save($pool->getItem('invalidated_item')->set('bar'));
        $pool->invalidateTags(['invalidated_tag']);

        $this->assertTrue($pool->getItem('invalidated_item')->isHit());
    }

    public function testItemSavedDuringInvalidationKeepsItsTags()
    {
        $pdo = new class('sqlite:'.self::$dbFile) extends \PDO {
            public ?\Closure $beforeTagsDelete = null;

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if ($this->beforeTagsDelete && str_starts_with($query, 'DELETE FROM cache_tags')) {
                    [$save, $this->beforeTagsDelete] = [$this->beforeTagsDelete, null];
                    $save();
                }

                return parent::prepare($query, $options);
            }
        };
        $pool = new PdoTagAwareAdapter($pdo, 'race');
        $otherPool = new PdoTagAwareAdapter(new \PDO('sqlite:'.self::$dbFile), 'race');

        $pool->save($pool->getItem('k')->set('foo')->tag('t'));
        $pdo->beforeTagsDelete = static fn () => $otherPool->save($otherPool->getItem('k')->set('bar')->tag('t'));
        $pool->invalidateTags(['t']);
        $this->assertTrue($pool->getItem('k')->isHit());

        $pool->invalidateTags(['t']);
        $this->assertFalse($pool->getItem('k')->isHit());
    }

    public function testStatementsDoNotMixNamedAndPositionalParameters()
    {
        $pdo = new class('sqlite:'.self::$dbFile) extends \PDO {
            public array $queries = [];

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->queries[] = $query;

                return parent::prepare($query, $options);
            }
        };

        $pool = new PdoTagAwareAdapter($pdo, 'ns');
        $pool->save($pool->getItem('foo')->set('bar')->tag(['tag1', 'tag2']));
        $pool->save($pool->getItem('foo')->set('bar')->tag('tag1'));
        $pool->deleteItem('foo');
        $pool->invalidateTags(['tag1']);

        $this->assertNotEmpty($pdo->queries);
        foreach ($pdo->queries as $query) {
            $this->assertFalse(str_contains($query, '?') && preg_match('/:\w/', $query), \sprintf('Query "%s" mixes named and positional parameters.', $query));
        }
    }

    public function testInvalidateTagsWithMissingTableWhenExecutionIsDeferred()
    {
        $exception = new \PDOException('The tags table does not exist.');
        $exception->errorInfo = ['42P01', 7, $exception->getMessage()];
        $statement = $this->createMock(\PDOStatement::class);
        $statement->expects($this->once())->method('execute')->willThrowException($exception);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')->willReturnMap([
            [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
            [\PDO::ATTR_DRIVER_NAME, 'pgsql'],
        ]);
        $pdo->expects($this->once())->method('prepare')->willReturn($statement);
        $pdo->expects($this->never())->method('exec');

        $pool = new PdoTagAwareAdapter($pdo);

        $this->assertTrue($pool->invalidateTags(['unused']));
    }

    public function testPruneCreatesMissingTagsTableWhenExecutionIsDeferred()
    {
        $pool = new PdoTagAwareAdapter($this->createConnectionWithMissingTagsTable());

        $this->assertTrue($pool->prune());
    }

    public function testPruneWithoutTables()
    {
        $pool = new PdoTagAwareAdapter('sqlite:'.$dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_cache'));

        try {
            $this->assertTrue($pool->prune());
            $this->assertTrue($pool->prune());
        } finally {
            @unlink($dbFile);
        }
    }

    public function testInvalidateTagsWithoutTables()
    {
        $pool = new PdoTagAwareAdapter('sqlite:'.$dbFile = tempnam(sys_get_temp_dir(), 'sf_sqlite_cache'));

        try {
            $this->assertTrue($pool->invalidateTags(['foo']));
            $this->assertTrue($pool->invalidateTags(['foo']));
        } finally {
            @unlink($dbFile);
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testInvalidateTagsWithMissingTablesDoesNotAbortPostgreSQLTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS cache_items, cache_tags');

        try {
            $pool = new PdoTagAwareAdapter($pdo);

            $pdo->beginTransaction();
            $this->assertTrue($pool->invalidateTags(['tag']));
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $this->assertTrue($pool->save($pool->getItem('key')->set('value')->tag('tag')));
            $pdo->commit();

            $this->assertSame('value', $pool->getItem('key')->get());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items, cache_tags');
        }
    }

    #[RequiresPhpExtension('pdo_pgsql')]
    #[Group('integration')]
    public function testDeleteItemWithMissingTagsTableDoesNotAbortPostgreSQLTransaction()
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $pdo = new \PDO('pgsql:host='.$host.';user=postgres;password=password');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('DROP TABLE IF EXISTS cache_items, cache_tags');

        try {
            $pool = new PdoTagAwareAdapter($pdo);
            $this->assertTrue($pool->save($pool->getItem('key')->set('value')->tag('tag')));
            $pdo->exec('DROP TABLE cache_tags');

            $pdo->beginTransaction();
            $pool->deleteItem('key');
            $this->assertSame('alive', $pdo->query("SELECT 'alive'")->fetchColumn());
            $pdo->commit();

            $this->assertFalse($pool->getItem('key')->isHit());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS cache_items, cache_tags');
        }
    }

    public function testOptionsAreNotExposedInTrace()
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            new PdoTagAwareAdapter('mysql://localhost/db', '', 0, ['db_password' => 's3cr3t']);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    private function createConnectionWithMissingTagsTable(): \PDO
    {
        $exception = new \PDOException('The tags table does not exist.');
        $exception->errorInfo = ['42P01', 7, $exception->getMessage()];
        $attempts = 0;
        $statement = $this->createMock(\PDOStatement::class);
        $statement->expects($this->exactly(2))->method('execute')->willReturnCallback(static function () use ($exception, &$attempts): bool {
            if (1 === ++$attempts) {
                throw $exception;
            }

            return true;
        });
        $pruneItems = $this->createStub(\PDOStatement::class);
        $pruneItems->method('execute')->willReturn(true);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')->willReturnMap([
            [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
            [\PDO::ATTR_DRIVER_NAME, 'pgsql'],
        ]);
        $pdo->expects($this->exactly(2))->method('prepare')->willReturnOnConsecutiveCalls($pruneItems, $statement);
        $pdo->expects($this->exactly(2))->method('exec')->willReturn(0);

        return $pdo;
    }

    public function testKeysEncodedForPostgreSQLAreFound()
    {
        $sqlite = $this->createCachePool();
        $sqlite->save($sqlite->getItem('create_tables')->set('foo')->tag('create_tables'));

        $pdo = new class('sqlite:'.self::$dbFile) extends \PDO {
            public function getAttribute(int $attribute): mixed
            {
                return match ($attribute) {
                    \PDO::ATTR_DRIVER_NAME => 'pgsql',
                    \PDO::ATTR_SERVER_VERSION => '16.0',
                    default => parent::getAttribute($attribute),
                };
            }
        };
        $cache = new PdoTagAwareAdapter($pdo, 'pgsql');

        foreach (['john%40example.com', "a\0b", "\xE9"] as $key) {
            $this->assertTrue($cache->save($cache->getItem($key)->set('value')->tag('100%')));
            $this->assertTrue($cache->getItem($key)->isHit());
            $this->assertTrue($cache->invalidateTags(['100%']));
            $this->assertFalse($cache->getItem($key)->isHit());
        }
    }
}
