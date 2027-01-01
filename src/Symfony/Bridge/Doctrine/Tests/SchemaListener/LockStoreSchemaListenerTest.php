<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\SchemaListener;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\LockStoreSchemaListener;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Store\DoctrineDbalStore;
use Symfony\Component\Lock\Store\PostgreSqlFencingStore;

class LockStoreSchemaListenerTest extends TestCase
{
    public function testPostGenerateSchemaLockPdo()
    {
        $schema = new Schema();
        $dbalConnection = $this->createStub(Connection::class);
        $dbalConnection->method('getConfiguration')->willReturn(new Configuration());
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())
            ->method('getConnection')
            ->willReturn($dbalConnection);
        $event = new GenerateSchemaEventArgs($entityManager, $schema);

        $lockStore = $this->createMock(DoctrineDbalStore::class);
        $lockStore->expects($this->once())
            ->method('configureSchema')
            ->with($schema, $this->callback(static fn () => true));

        $subscriber = new LockStoreSchemaListener((static fn () => yield $lockStore)());
        $subscriber->postGenerateSchema($event);
    }

    #[Group('integration')]
    #[RequiresPhpExtension('pdo_pgsql')]
    public function testPostGenerateSchemaForFencingStore()
    {
        if (!class_exists(PostgreSqlFencingStore::class)) {
            $this->markTestSkipped('Requires symfony/lock 8.3 or later.');
        }

        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => $host, 'user' => 'postgres', 'password' => 'password', 'dbname' => 'postgres']);
        $namespace = 'fencing_'.bin2hex(random_bytes(8));
        $connection->executeStatement('CREATE SCHEMA '.$namespace);

        try {
            $connection->executeStatement('SET search_path TO '.$namespace);
            $entityManager = $this->createStub(EntityManagerInterface::class);
            $entityManager->method('getConnection')->willReturn($connection);
            $event = new GenerateSchemaEventArgs($entityManager, new Schema());
            $store = new PostgreSqlFencingStore($connection);
            $listener = new LockStoreSchemaListener([$store, $store]);
            $listener->postGenerateSchema($event);

            $table = $event->getSchema()->getTable('lock_generations');
            $connection->createSchemaManager()->createTable($table);
            $store->save($key = new Key('result'));
            $this->assertSame('1', PostgreSqlFencingStore::getToken($key));
            $this->assertSame(6, (int) $connection->fetchOne("SELECT datetime_precision FROM information_schema.columns WHERE table_schema = ? AND table_name = 'lock_generations' AND column_name = 'expires_at'", [$namespace]));
        } finally {
            $connection->executeStatement('DROP SCHEMA '.$namespace.' CASCADE');
        }
    }

    public function testPostGenerateSchemaRespectsSchemaFilter()
    {
        $schema = new Schema();

        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter(static fn (string $tableName) => 'lock_keys' !== $tableName);

        $dbalConnection = $this->createStub(Connection::class);
        $dbalConnection->method('getConfiguration')->willReturn($configuration);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($dbalConnection);
        $event = new GenerateSchemaEventArgs($entityManager, $schema);

        $lockStore = $this->createStub(DoctrineDbalStore::class);
        $lockStore->method('configureSchema')
            ->willReturnCallback(static function (Schema $schema) {
                if (method_exists($schema, 'edit')) {
                    $table = Table::editor()
                        ->setUnquotedName('lock_keys')
                        ->addColumn(Column::editor()->setUnquotedName('key_id')->setTypeName('string')->create())
                        ->create();

                    return $schema->edit()->addTable($table)->create();
                }

                $schema->createTable('lock_keys')->addColumn('key_id', 'string');

                return $schema;
            });

        $listener = new LockStoreSchemaListener([$lockStore]);
        $listener->postGenerateSchema($event);

        $this->assertFalse($event->getSchema()->hasTable('lock_keys'));
    }
}
