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
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\ResetPasswordDoctrineSchemaListener;
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;

class ResetPasswordDoctrineSchemaListenerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!interface_exists(ResetPasswordRequestStorageInterface::class)) {
            self::markTestSkipped('This test requires symfony/security-core 8.3 or higher.');
        }
    }

    public function testTheTableOfTheStorageIsAddedToTheSchema()
    {
        $connection = $this->createConnection(new Configuration());

        $schema = $this->generateSchema($connection, new DoctrineResetPasswordRequestStorage($connection));

        $this->assertTrue($schema->hasTable('reset_password_token'));
    }

    public function testTheSchemaFilterIsRespected()
    {
        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter(static fn (string $tableName) => 'reset_password_token' !== $tableName);
        $connection = $this->createConnection($configuration);

        $schema = $this->generateSchema($connection, new DoctrineResetPasswordRequestStorage($connection));

        $this->assertFalse($schema->hasTable('reset_password_token'));
    }

    public function testOtherStoragesAreIgnored()
    {
        $schema = $this->generateSchema($this->createConnection(new Configuration()), $this->createStub(ResetPasswordRequestStorageInterface::class));

        $this->assertSame([], $schema->getTables());
    }

    public function testTheStoragesOfAConnectionShareTheTable()
    {
        $connection = $this->createConnection(new Configuration());

        $schema = $this->generateSchema($connection, $this->createStub(ResetPasswordRequestStorageInterface::class), new DoctrineResetPasswordRequestStorage($connection), new DoctrineResetPasswordRequestStorage($connection, 'admins'));

        $this->assertCount(1, $schema->getTables());
        $this->assertTrue($schema->hasTable('reset_password_token'));
    }

    private function createConnection(Configuration $configuration): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getConfiguration')->willReturn($configuration);

        return $connection;
    }

    private function generateSchema(Connection $connection, ResetPasswordRequestStorageInterface ...$storages): Schema
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        (new ResetPasswordDoctrineSchemaListener($storages))->postGenerateSchema($event);

        return $event->getSchema();
    }
}
