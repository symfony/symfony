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
use Symfony\Bridge\Doctrine\SchemaListener\NotifierInboxDoctrineSchemaListener;
use Symfony\Component\Notifier\Inbox\DoctrineDbalInbox;
use Symfony\Component\Notifier\Inbox\InboxInterface;

#[RequiresPhpExtension('pdo_sqlite')]
class NotifierInboxDoctrineSchemaListenerTest extends TestCase
{
    public function testPostGenerateSchema()
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        new NotifierInboxDoctrineSchemaListener(new DoctrineDbalInbox($connection, 'app_inbox'))->postGenerateSchema($event);

        $this->assertTrue($event->getSchema()->hasTable('app_inbox'));
    }

    public function testPostGenerateSchemaRespectsSchemaFilter()
    {
        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter(static fn (string $tableName) => 'notifier_inbox' !== $tableName);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        new NotifierInboxDoctrineSchemaListener(new DoctrineDbalInbox($connection))->postGenerateSchema($event);

        $this->assertFalse($event->getSchema()->hasTable('notifier_inbox'));
    }

    public function testPostGenerateSchemaIgnoresOtherInboxes()
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $event = new GenerateSchemaEventArgs($entityManager, new Schema());

        new NotifierInboxDoctrineSchemaListener($this->createStub(InboxInterface::class))->postGenerateSchema($event);

        $this->assertSame([], $event->getSchema()->getTables());
    }
}
