<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SchemaListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaOperation;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\Mapping\MappingException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\AbstractSchemaListener;
use Symfony\Bridge\Doctrine\Tests\DoctrineTestHelper;
use Symfony\Bridge\Doctrine\Tests\Fixtures\DoctrineLoaderEmbed;
use Symfony\Bridge\Doctrine\Tests\Fixtures\DoctrineLoaderParentEntity;
use Symfony\Bridge\Doctrine\Tests\Fixtures\Employee;
use Symfony\Bridge\Doctrine\Tests\Fixtures\Person;
use Symfony\Bridge\Doctrine\Tests\Fixtures\SingleIntIdEntity;
use Symfony\Bridge\Doctrine\Tests\Fixtures\SingleStringIdEntity;

#[RequiresPhpExtension('pdo_sqlite')]
class AbstractSchemaListenerTest extends TestCase
{
    #[RequiresMethod(GenerateSchemaEventArgs::class, 'getOperation')]
    public function testPartialSchemaOperation()
    {
        $entityManager = self::createEntityManager([SingleIntIdEntity::class, SingleStringIdEntity::class]);
        $schemaTool = new SchemaTool($entityManager);
        $someTables = $schemaTool->getSchemaFromMetadata([$entityManager->getClassMetadata(SingleIntIdEntity::class)]);
        $allTables = $schemaTool->getSchemaFromMetadata($entityManager->getMetadataFactory()->getAllMetadata());

        $this->assertTrue($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $someTables, SchemaOperation::Create)));
        $this->assertTrue($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $someTables, SchemaOperation::Drop)));
        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $someTables, SchemaOperation::Update)));
        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $someTables)));
        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $allTables, SchemaOperation::Create)));
        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $allTables, SchemaOperation::Drop)));
    }

    #[RequiresMethod(GenerateSchemaEventArgs::class, 'getOperation')]
    #[DataProvider('provideClassesWithoutTheirOwnTable')]
    public function testClassesWithoutTheirOwnTableDoNotMakeTheOperationPartial(array $classNames)
    {
        $entityManager = self::createEntityManager($classNames);
        $schema = (new SchemaTool($entityManager))->getSchemaFromMetadata($entityManager->getMetadataFactory()->getAllMetadata());

        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $schema, SchemaOperation::Drop)));
    }

    public static function provideClassesWithoutTheirOwnTable(): iterable
    {
        yield 'mapped superclass' => [[SingleIntIdEntity::class, DoctrineLoaderParentEntity::class]];
        yield 'embeddable' => [[SingleIntIdEntity::class, DoctrineLoaderEmbed::class]];
        yield 'single table inheritance' => [[Person::class, Employee::class]];
    }

    #[RequiresMethod(GenerateSchemaEventArgs::class, 'getOperation')]
    public function testIgnoredClassesDoNotMakeTheOperationPartial()
    {
        $entityManager = self::createEntityManager([SingleIntIdEntity::class, SingleStringIdEntity::class]);
        $entityManager->getConfiguration()->setSchemaIgnoreClasses([SingleStringIdEntity::class]);
        $schema = (new SchemaTool($entityManager))->getSchemaFromMetadata($entityManager->getMetadataFactory()->getAllMetadata());

        $this->assertFalse($schema->hasTable('SingleStringIdEntity'));
        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $schema, SchemaOperation::Drop)));
    }

    #[RequiresMethod(GenerateSchemaEventArgs::class, 'getOperation')]
    public function testOperationIsNotPartialWhenEntitiesCannotBeListed()
    {
        $config = DoctrineTestHelper::createTestConfiguration();
        $config->setMetadataDriverImpl(new class([]) extends AttributeDriver {
            public function getAllClassNames(): array
            {
                throw new MappingException('The entities cannot be listed.');
            }
        });
        $entityManager = DoctrineTestHelper::createTestEntityManager($config);
        $schema = (new SchemaTool($entityManager))->getSchemaFromMetadata([$entityManager->getClassMetadata(SingleIntIdEntity::class)]);

        $this->assertFalse($this->isPartialSchemaOperation(new GenerateSchemaEventArgs($entityManager, $schema, SchemaOperation::Drop)));
    }

    public function testSameDatabaseChecker()
    {
        $connectionParams = [
            'dbname' => ':memory:',
            'driver' => 'pdo_sqlite',
        ];
        // Create two distinct in-memory SQLite databases
        $connection1 = DriverManager::getConnection($connectionParams);
        $connection2 = DriverManager::getConnection($connectionParams);

        self::assertTrue($this->getIsSameDatabaseChecker($connection1)($connection1->executeStatement(...)));
        self::assertFalse($this->getIsSameDatabaseChecker($connection1)($connection2->executeStatement(...)));

        $remainingTables = $connection1->executeQuery('SELECT name FROM sqlite_schema WHERE name <> "sqlite_sequence"')->fetchFirstColumn();
        self::assertSame([], $remainingTables, 'Temporary table was dropped');
    }

    private function getIsSameDatabaseChecker(Connection $connection): \Closure
    {
        return (new class extends AbstractSchemaListener {
            public function postGenerateSchema($event): void
            {
            }

            public function getIsSameDatabaseChecker(Connection $connection): \Closure
            {
                return parent::getIsSameDatabaseChecker($connection);
            }
        })->getIsSameDatabaseChecker($connection);
    }

    private function isPartialSchemaOperation(GenerateSchemaEventArgs $event): bool
    {
        return (new class extends AbstractSchemaListener {
            public function postGenerateSchema($event): void
            {
            }

            public function isPartialSchemaOperation(GenerateSchemaEventArgs $event): bool
            {
                return parent::isPartialSchemaOperation($event);
            }
        })->isPartialSchemaOperation($event);
    }

    private static function createEntityManager(array $classNames): EntityManager
    {
        $config = DoctrineTestHelper::createTestConfiguration();
        $config->setMetadataDriverImpl(new class($classNames) extends AttributeDriver {
            public function __construct(private readonly array $entityClassNames)
            {
                parent::__construct([]);
            }

            public function getAllClassNames(): array
            {
                return $this->entityClassNames;
            }
        });

        return DoctrineTestHelper::createTestEntityManager($config);
    }
}
