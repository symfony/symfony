<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\SchemaListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaOperation;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\KeyManagement\Bridge\DoctrineDbal\DataKeyStore;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\SchemaListener\DataKeyStoreSchemaListener;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\PlainEntity;

/**
 * These run against a real store on an in-memory database.
 *
 * The store is final, so its configureSchema() is exercised rather than a mock of it.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class DataKeyStoreSchemaListenerTest extends TestCase
{
    public function testTheTableTheStoreNeedsJoinsTheSchema()
    {
        $connection = self::connection();
        $event = $this->event($connection, new Schema());

        (new DataKeyStoreSchemaListener([self::store($connection)]))->postGenerateSchema($event);

        $table = $event->getSchema()->getTable('key_management_data_keys');

        $this->assertSame(
            ['id', 'scope', 'key_material', 'master_key_id', 'client', 'binding'],
            array_map(static fn ($column) => $column->getObjectName()->toString(), $table->getColumns()),
        );
    }

    #[RequiresMethod(GenerateSchemaEventArgs::class, 'getOperation')]
    public function testCreatingOrDroppingSomeEntitiesLeavesTheTableOut()
    {
        $connection = self::connection();
        $config = ORMSetup::createConfiguration(true);
        $config->setMetadataDriverImpl(new class([]) extends AttributeDriver {
            public function getAllClassNames(): array
            {
                return [PlainEntity::class];
            }
        });
        $config->enableNativeLazyObjects(true);
        $entityManager = new EntityManager($connection, $config);

        foreach ([SchemaOperation::Create, SchemaOperation::Drop] as $operation) {
            $event = new GenerateSchemaEventArgs($entityManager, new Schema(), $operation);

            (new DataKeyStoreSchemaListener([self::store($connection)]))->postGenerateSchema($event);

            $this->assertFalse($event->getSchema()->hasTable(DataKeyStore::DEFAULT_TABLE));
        }
    }

    public function testTheConfiguredTableNameIsTheOneAdded()
    {
        $connection = self::connection();
        $event = $this->event($connection, new Schema());

        (new DataKeyStoreSchemaListener([self::store($connection, 'app_data_keys')]))->postGenerateSchema($event);

        $this->assertTrue($event->getSchema()->hasTable('app_data_keys'));
        $this->assertFalse($event->getSchema()->hasTable('key_management_data_keys'));
    }

    public function testAStoreOfAnotherKindIsIgnored()
    {
        $event = $this->event(self::connection(), new Schema());

        (new DataKeyStoreSchemaListener([new \stdClass()]))->postGenerateSchema($event);

        $this->assertSame([], $event->getSchema()->getTables());
    }

    public function testPostGenerateSchemaRespectsSchemaFilter()
    {
        $connection = self::connection();
        $connection->getConfiguration()->setSchemaAssetsFilter(static fn (string $table): bool => 'key_management_data_keys' !== $table);

        $event = $this->event($connection, new Schema());

        (new DataKeyStoreSchemaListener([self::store($connection)]))->postGenerateSchema($event);

        $this->assertFalse($event->getSchema()->hasTable('key_management_data_keys'));
    }

    private static function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private static function store(Connection $connection, string $table = DataKeyStore::DEFAULT_TABLE): DataKeyStore
    {
        return new DataKeyStore($connection, new ServiceLocator([]), 'app', 'app-key', 'secret', $table);
    }

    private function event(Connection $connection, Schema $schema): GenerateSchemaEventArgs
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new GenerateSchemaEventArgs($entityManager, $schema);
    }
}
