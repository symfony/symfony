<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\OneTimeTask\Store;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRecord;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;

/**
 * Records the one-time tasks in a database table.
 *
 * The table is created the first time it is needed. It can also be created by a migration:
 * its definition is added to the schema of Doctrine ORM by the schema listener of the Doctrine bridge.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class DoctrineDbalStore implements OneTimeTaskStoreInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $tableName = 'scheduler_one_time_tasks',
    ) {
    }

    public function create(string $id, OneTimeTaskState $state, \DateTimeImmutable $now): bool
    {
        try {
            return $this->insert($id, $state, $now);
        } catch (TableNotFoundException) {
            // inside a transaction, the failed statement may have aborted it: creating the table is left to its owner
            if ($this->connection->isTransactionActive()) {
                throw new LogicException(\sprintf('The "%s" table does not exist and cannot be created inside a transaction: create it first, with a migration or with "%s::setup()".', $this->tableName, self::class));
            }

            $this->setup();

            return $this->insert($id, $state, $now);
        }
    }

    public function transition(string $id, OneTimeTaskState $to, \DateTimeImmutable $now, array $from = [], ?string $error = null): void
    {
        $sql = "UPDATE $this->tableName SET state = ?, updated_at = ?, error = ? WHERE id = ?";
        $params = [$to->value, self::toUtc($now), $error, $id];
        $types = [ParameterType::STRING, Types::DATETIME_IMMUTABLE, ParameterType::STRING, ParameterType::STRING];

        if ($from) {
            $sql .= ' AND state IN (?)';
            $params[] = array_map(static fn (OneTimeTaskState $state): string => $state->value, $from);
            $types[] = ArrayParameterType::STRING;
        }

        try {
            $this->connection->executeStatement($sql, $params, $types);
        } catch (TableNotFoundException) {
            // no table, no record
        }
    }

    public function forget(string $id, array $from = []): void
    {
        $sql = "DELETE FROM $this->tableName WHERE id = ?";
        $params = [$id];
        $types = [ParameterType::STRING];

        if ($from) {
            $sql .= ' AND state IN (?)';
            $params[] = array_map(static fn (OneTimeTaskState $state): string => $state->value, $from);
            $types[] = ArrayParameterType::STRING;
        }

        try {
            $this->connection->executeStatement($sql, $params, $types);
        } catch (TableNotFoundException) {
            // no table, no record
        }
    }

    public function get(string $id): ?OneTimeTaskRecord
    {
        try {
            $row = $this->connection->fetchAssociative("SELECT id, state, created_at, updated_at, error FROM $this->tableName WHERE id = ?", [$id]);
        } catch (TableNotFoundException) {
            return null;
        }

        return $row ? self::createRecord($row) : null;
    }

    public function all(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative("SELECT id, state, created_at, updated_at, error FROM $this->tableName ORDER BY id");
        } catch (TableNotFoundException) {
            return [];
        }

        $records = [];
        foreach ($rows as $row) {
            $record = self::createRecord($row);
            $records[$record->id] = $record;
        }
        ksort($records, \SORT_STRING);

        return $records;
    }

    /**
     * Creates the table, unless it exists already.
     */
    public function setup(): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $schema = new Schema([], [], $schemaManager->createSchemaConfig());
        $table = $this->configureSchema($schema, $this->connection, static fn (): bool => true)->getTable($this->tableName);

        try {
            $schemaManager->createTable($table);
        } catch (TableExistsException) {
        }
    }

    /**
     * Adds the table of the store to the schema of a connection, when that connection reaches the database of the store.
     *
     * @param \Closure(\Closure(string): mixed): bool $isSameDatabase
     *
     * @param-immediately-invoked-callable $isSameDatabase
     */
    public function configureSchema(Schema $schema, Connection $forConnection, \Closure $isSameDatabase): Schema
    {
        if ($schema->hasTable($this->tableName)) {
            return $schema;
        }

        if ($forConnection !== $this->connection && !$isSameDatabase($this->connection->executeStatement(...))) {
            return $schema;
        }

        if (method_exists($schema, 'edit')) {
            return $schema->edit()->addTable($this->buildSchemaTable())->create();
        }

        $this->configureSchemaTable($schema->createTable($this->tableName));

        return $schema;
    }

    private function insert(string $id, OneTimeTaskState $state, \DateTimeImmutable $now): bool
    {
        $now = self::toUtc($now);

        // the nested transaction is a savepoint, so that a failed insert doesn't abort a transaction of the caller on PostgreSQL
        $this->connection->beginTransaction();

        try {
            $this->connection->insert($this->tableName, ['id' => $id, 'state' => $state->value, 'created_at' => $now, 'updated_at' => $now], ['created_at' => Types::DATETIME_IMMUTABLE, 'updated_at' => Types::DATETIME_IMMUTABLE]);
            $this->connection->commit();
        } catch (UniqueConstraintViolationException) {
            $this->connection->rollBack();

            return false;
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function createRecord(array $row): OneTimeTaskRecord
    {
        // some platforms return the names of the columns in upper case
        $row = array_change_key_case($row);
        $utc = new \DateTimeZone('UTC');

        return new OneTimeTaskRecord(
            (string) $row['id'],
            OneTimeTaskState::from((string) $row['state']),
            new \DateTimeImmutable((string) $row['created_at'], $utc),
            new \DateTimeImmutable((string) $row['updated_at'], $utc),
            null === $row['error'] ? null : (string) $row['error'],
        );
    }

    /**
     * The dates are stored in UTC, whatever the timezone of the clock and of the processes that read them.
     */
    private static function toUtc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTimezone(new \DateTimeZone('UTC'));
    }

    private function buildSchemaTable(): Table
    {
        return Table::editor()
            ->setUnquotedName($this->tableName)
            // MySQL 5.6 only supports 191 characters on an indexed column in utf8mb4 mode
            ->addColumn(Column::editor()->setUnquotedName('id')->setTypeName(Types::STRING)->setLength(190)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('state')->setTypeName(Types::STRING)->setLength(32)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('error')->setTypeName(Types::TEXT)->setNotNull(false)->create())
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true))
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     */
    private function configureSchemaTable(Table $table): void
    {
        // MySQL 5.6 only supports 191 characters on an indexed column in utf8mb4 mode
        $table->addColumn('id', Types::STRING, ['length' => 190, 'notnull' => true]);
        $table->addColumn('state', Types::STRING, ['length' => 32, 'notnull' => true]);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
        $table->addColumn('updated_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
        $table->addColumn('error', Types::TEXT, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true));
    }
}
