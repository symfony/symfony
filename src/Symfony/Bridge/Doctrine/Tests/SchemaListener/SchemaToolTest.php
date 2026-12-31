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

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\DoctrineDbalCacheAdapterSchemaListener;
use Symfony\Bridge\Doctrine\SchemaListener\LockStoreSchemaListener;
use Symfony\Bridge\Doctrine\SchemaListener\MessengerInboxDoctrineSchemaListener;
use Symfony\Bridge\Doctrine\SchemaListener\MessengerTransportDoctrineSchemaListener;
use Symfony\Bridge\Doctrine\SchemaListener\PdoSessionHandlerSchemaListener;
use Symfony\Bridge\Doctrine\SchemaListener\RememberMeTokenProviderDoctrineSchemaListener;
use Symfony\Bridge\Doctrine\SchemaListener\ResetPasswordDoctrineSchemaListener;
use Symfony\Bridge\Doctrine\Security\RememberMe\DoctrineTokenProvider;
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Bridge\Doctrine\Tests\DoctrineTestHelper;
use Symfony\Bridge\Doctrine\Tests\Fixtures\SingleIntIdEntity;
use Symfony\Bridge\Doctrine\Tests\Fixtures\SingleStringIdEntity;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\Lock\Store\DoctrineDbalStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Inbox\DoctrineInbox;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as MessengerConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Http\RememberMe\PersistentRememberMeHandler;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresMethod(GenerateSchemaEventArgs::class, 'getOperation')]
class SchemaToolTest extends TestCase
{
    #[DataProvider('provideListeners')]
    public function testRecreatingSomeEntitiesKeepsStandaloneTables(\Closure $createListener, string $table)
    {
        $entityManager = self::createEntityManager($createListener);
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        $schemaTool = new SchemaTool($entityManager);
        $someEntities = [$entityManager->getClassMetadata(SingleIntIdEntity::class)];

        $schemaTool->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        $this->assertTrue($schemaManager->tablesExist([$table]));

        $schemaTool->dropSchema($someEntities);
        $this->assertFalse($schemaManager->tablesExist(['SingleIntIdEntity']));
        $this->assertTrue($schemaManager->tablesExist([$table]));

        $schemaTool->createSchema($someEntities);
        $this->assertTrue($schemaManager->tablesExist(['SingleIntIdEntity', $table]));
    }

    #[DataProvider('provideListeners')]
    public function testCreatingSomeEntitiesLeavesStandaloneTablesOut(\Closure $createListener, string $table)
    {
        $entityManager = self::createEntityManager($createListener);

        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(SingleIntIdEntity::class)]);

        $this->assertTrue($entityManager->getConnection()->createSchemaManager()->tablesExist(['SingleIntIdEntity']));
        $this->assertFalse($entityManager->getConnection()->createSchemaManager()->tablesExist([$table]));
    }

    #[DataProvider('provideListeners')]
    public function testCreatingAndDroppingAllEntitiesIncludesStandaloneTables(\Closure $createListener, string $table)
    {
        $entityManager = self::createEntityManager($createListener);
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        $schemaTool = new SchemaTool($entityManager);
        $allEntities = $entityManager->getMetadataFactory()->getAllMetadata();

        $schemaTool->createSchema($allEntities);
        $this->assertTrue($schemaManager->tablesExist([$table]));

        $schemaTool->dropSchema($allEntities);
        $this->assertFalse($schemaManager->tablesExist([$table]));
    }

    #[DataProvider('provideListeners')]
    public function testSchemaOfSomeEntitiesIncludesStandaloneTables(\Closure $createListener, string $table)
    {
        $entityManager = self::createEntityManager($createListener);
        $schemaTool = new SchemaTool($entityManager);
        $someEntities = [$entityManager->getClassMetadata(SingleIntIdEntity::class)];

        $this->assertTrue($schemaTool->getSchemaFromMetadata($someEntities)->hasTable($table));
        $this->assertStringContainsString($table, implode("\n", $schemaTool->getUpdateSchemaSql($someEntities)));
    }

    public static function provideListeners(): iterable
    {
        yield 'cache' => [static fn (Connection $connection) => new DoctrineDbalCacheAdapterSchemaListener([new DoctrineDbalAdapter($connection)]), 'cache_items'];
        yield 'lock' => [static fn (Connection $connection) => new LockStoreSchemaListener([new DoctrineDbalStore($connection)]), 'lock_keys'];
        yield 'messenger' => [static fn (Connection $connection) => new MessengerTransportDoctrineSchemaListener([new DoctrineTransport(new MessengerConnection([], $connection), new PhpSerializer())]), 'messenger_messages'];
        yield 'inbox' => [static fn (Connection $connection) => new MessengerInboxDoctrineSchemaListener([new DoctrineInbox($connection)]), 'messenger_inbox'];
        yield 'session' => [static fn (Connection $connection) => new PdoSessionHandlerSchemaListener(new PdoSessionHandler($connection->getNativeConnection())), 'sessions'];
        yield 'remember me' => [static function (Connection $connection) {
            if (!class_exists(PersistentRememberMeHandler::class)) {
                self::markTestSkipped('This test requires symfony/security-http.');
            }

            return new RememberMeTokenProviderDoctrineSchemaListener([new PersistentRememberMeHandler(new DoctrineTokenProvider($connection), new InMemoryUserProvider(), new RequestStack(), [])]);
        }, 'rememberme_token'];
        yield 'reset password' => [static function (Connection $connection) {
            if (!interface_exists(ResetPasswordRequestStorageInterface::class)) {
                self::markTestSkipped('This test requires symfony/security-core 8.3 or higher.');
            }

            return new ResetPasswordDoctrineSchemaListener([new DoctrineResetPasswordRequestStorage($connection)]);
        }, 'reset_password_token'];
    }

    private static function createEntityManager(\Closure $createListener): EntityManager
    {
        $config = DoctrineTestHelper::createTestConfiguration();
        $config->setMetadataDriverImpl(new class([]) extends AttributeDriver {
            public function getAllClassNames(): array
            {
                return [SingleIntIdEntity::class, SingleStringIdEntity::class];
            }
        });
        $entityManager = DoctrineTestHelper::createTestEntityManager($config);
        $entityManager->getEventManager()->addEventListener([ToolEvents::postGenerateSchema], $createListener($entityManager->getConnection()));

        return $entityManager;
    }
}
