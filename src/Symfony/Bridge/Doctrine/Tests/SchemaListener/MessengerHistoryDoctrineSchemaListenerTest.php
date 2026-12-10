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
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\MessengerHistoryDoctrineSchemaListener;
use Symfony\Component\Messenger\Bridge\Doctrine\History\DoctrineHistoryStore;

#[RequiresPhpExtension('pdo_sqlite')]
class MessengerHistoryDoctrineSchemaListenerTest extends TestCase
{
    public function testPostGenerateSchema()
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        $listener = new MessengerHistoryDoctrineSchemaListener(new DoctrineHistoryStore($connection, 'handled_messages'));
        $listener->postGenerateSchema($event);

        $this->assertTrue($event->getSchema()->hasTable('handled_messages'));
    }

    public function testPostGenerateSchemaRespectsSchemaFilter()
    {
        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter(static fn (string $tableName) => 'messenger_history' !== $tableName);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        $listener = new MessengerHistoryDoctrineSchemaListener(new DoctrineHistoryStore($connection));
        $listener->postGenerateSchema($event);

        $this->assertFalse($event->getSchema()->hasTable('messenger_history'));
    }

    public function testPostGenerateSchemaIgnoresAnotherStore()
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        $listener = new MessengerHistoryDoctrineSchemaListener(new \stdClass());
        $listener->postGenerateSchema($event);

        $this->assertSame([], $event->getSchema()->getTables());
    }
}
