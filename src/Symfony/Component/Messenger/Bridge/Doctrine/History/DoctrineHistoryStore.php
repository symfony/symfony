<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\History;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\History\HistoryStoreInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;

/**
 * Stores the history of the handled messages in a database table.
 *
 * The table is created on the first entry, unless a database transaction is active.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class DoctrineHistoryStore implements HistoryStoreInterface, SetupableTransportInterface
{
    /**
     * @param int   $retention     The number of seconds an entry is kept
     * @param float $gcProbability The probability, from 0 to 1, that adding an entry removes the expired ones
     */
    public function __construct(
        private Connection $connection,
        private string $tableName = 'messenger_history',
        private int $retention = 2592000,
        private float $gcProbability = 0.001,
    ) {
    }

    public function add(HistoryEntry $entry): void
    {
        $handledAt = $entry->handledAt->setTimezone(new \DateTimeZone('UTC'));
        $row = [
            'message_class' => $entry->messageClass,
            'transport_name' => $entry->transportName,
            'handled_at' => $handledAt,
            'duration' => $entry->duration,
            'retry_count' => $entry->retryCount,
            'error' => $entry->error,
            'body' => $entry->encodedEnvelope['body'] ?? null,
            'headers' => isset($entry->encodedEnvelope['headers']) ? json_encode($entry->encodedEnvelope['headers'], \JSON_THROW_ON_ERROR) : null,
        ];
        $types = ['handled_at' => Types::DATETIME_IMMUTABLE, 'duration' => Types::INTEGER, 'retry_count' => Types::INTEGER];

        try {
            $this->connection->insert($this->tableName, $row, $types);
        } catch (TableNotFoundException $e) {
            // creating the table would commit the transaction on some platforms, and the failed insert aborted it on others
            if ($this->connection->isTransactionActive()) {
                throw $e;
            }

            $this->setup();
            $this->connection->insert($this->tableName, $row, $types);
        }

        if ($this->gcProbability > 0 && (1.0 === $this->gcProbability || (random_int(0, \PHP_INT_MAX) / \PHP_INT_MAX) <= $this->gcProbability)) {
            $this->connection->executeStatement("DELETE FROM $this->tableName WHERE handled_at < ?", [$handledAt->modify(\sprintf('-%d seconds', $this->retention))], [Types::DATETIME_IMMUTABLE]);
        }
    }

    public function find(string $id): ?HistoryEntry
    {
        if (!ctype_digit($id)) {
            return null;
        }

        try {
            $row = $this->connection->fetchAssociative("SELECT * FROM $this->tableName WHERE id = ?", [$id]);
        } catch (TableNotFoundException) {
            return null;
        }

        return $row ? $this->createEntry($row) : null;
    }

    public function all(int $limit = 50, ?string $messageClass = null): iterable
    {
        $queryBuilder = $this->connection->createQueryBuilder()
            ->select('h.*')
            ->from($this->tableName, 'h')
            ->orderBy('h.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $messageClass) {
            $queryBuilder->where('h.message_class = ?')->setParameter(0, $messageClass);
        }

        try {
            $rows = $queryBuilder->executeQuery()->fetchAllAssociative();
        } catch (TableNotFoundException) {
            return [];
        }

        return array_map($this->createEntry(...), $rows);
    }

    public function setup(): void
    {
        $schema = new Schema([], [], $this->connection->createSchemaManager()->createSchemaConfig());
        $table = $this->configureSchema($schema, $this->connection, static fn (): bool => true)->getTable($this->tableName);

        try {
            $this->connection->createSchemaManager()->createTable($table);
        } catch (TableExistsException) {
        }
    }

    /**
     * Adds the table of the history to the schema of a connection, when that connection reaches the database of the history.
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

    /**
     * @param array<string, mixed> $row
     */
    private function createEntry(array $row): HistoryEntry
    {
        // Oracle returns the column names in upper case
        $row = array_change_key_case($row);

        return new HistoryEntry(
            $row['message_class'],
            $row['transport_name'],
            new \DateTimeImmutable($row['handled_at'], new \DateTimeZone('UTC')),
            (int) $row['duration'],
            (int) $row['retry_count'],
            $row['error'],
            null === $row['body'] ? null : ['body' => $row['body']] + (null === $row['headers'] ? [] : ['headers' => json_decode($row['headers'], true, 512, \JSON_THROW_ON_ERROR)]),
            (string) $row['id'],
        );
    }

    private function buildSchemaTable(): Table
    {
        return Table::editor()
            ->setUnquotedName($this->tableName)
            ->addColumn(Column::editor()->setUnquotedName('id')->setTypeName(Types::BIGINT)->setNotNull(true)->setAutoincrement(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('message_class')->setTypeName(Types::STRING)->setLength(255)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('transport_name')->setTypeName(Types::STRING)->setLength(190)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('handled_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('duration')->setTypeName(Types::INTEGER)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('retry_count')->setTypeName(Types::INTEGER)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('error')->setTypeName(Types::TEXT)->setNotNull(false)->create())
            ->addColumn(Column::editor()->setUnquotedName('body')->setTypeName(Types::TEXT)->setNotNull(false)->create())
            ->addColumn(Column::editor()->setUnquotedName('headers')->setTypeName(Types::TEXT)->setNotNull(false)->create())
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true))
            ->addIndex(Index::editor()->setUnquotedColumnNames('handled_at'))
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     */
    private function configureSchemaTable(Table $table): void
    {
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('message_class', Types::STRING, ['length' => 255, 'notnull' => true]);
        $table->addColumn('transport_name', Types::STRING, ['length' => 190, 'notnull' => true]);
        $table->addColumn('handled_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
        $table->addColumn('duration', Types::INTEGER, ['notnull' => true]);
        $table->addColumn('retry_count', Types::INTEGER, ['notnull' => true]);
        $table->addColumn('error', Types::TEXT, ['notnull' => false]);
        $table->addColumn('body', Types::TEXT, ['notnull' => false]);
        $table->addColumn('headers', Types::TEXT, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true));
        $table->addIndex(['handled_at']);
    }
}
