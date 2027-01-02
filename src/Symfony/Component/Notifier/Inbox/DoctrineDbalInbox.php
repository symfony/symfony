<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Inbox;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Recipient\InboxRecipientInterface;

/**
 * Stores the notifications of recipients in a database table.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class DoctrineDbalInbox implements InboxInterface
{
    public function __construct(
        private Connection $connection,
        private string $tableName = 'notifier_inbox',
        private ?ClockInterface $clock = null,
    ) {
    }

    public function add(InboxRecipientInterface $recipient, InboxMessage $message): void
    {
        $this->connection->insert($this->tableName, [
            'recipient_id' => $recipient->getInboxId(),
            'subject' => $message->subject,
            'content' => $message->content,
            'importance' => $message->importance,
            'type' => $message->type,
            'context' => $message->context,
            'created_at' => $this->now(),
        ], [
            'context' => Types::JSON,
            'created_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function find(InboxRecipientInterface $recipient, string $id): ?StoredInboxMessage
    {
        if (!self::isValidId($id)) {
            return null;
        }

        $row = $this->createQueryBuilder($recipient)
            ->select('*')
            ->andWhere('id = :id')
            ->setParameter('id', $id, ParameterType::INTEGER)
            ->fetchAssociative();

        return $row ? $this->hydrate($row) : null;
    }

    public function list(InboxRecipientInterface $recipient, ?int $limit = null, int $offset = 0, bool $unreadOnly = false): array
    {
        if (null !== $limit && $limit < 1) {
            throw new InvalidArgumentException(\sprintf('The limit must be greater than 0, "%d" given.', $limit));
        }

        if ($offset < 0) {
            throw new InvalidArgumentException(\sprintf('The offset must be greater than or equal to 0, "%d" given.', $offset));
        }

        $query = $this->createQueryBuilder($recipient)
            ->select('*')
            ->orderBy('id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit);

        if ($unreadOnly) {
            $query->andWhere('read_at IS NULL');
        }

        return array_map($this->hydrate(...), $query->fetchAllAssociative());
    }

    public function countUnread(InboxRecipientInterface $recipient): int
    {
        return (int) $this->createQueryBuilder($recipient)
            ->select('COUNT(*)')
            ->andWhere('read_at IS NULL')
            ->fetchOne();
    }

    public function markAsRead(InboxRecipientInterface $recipient, ?array $ids = null): void
    {
        if (null !== $ids && !$ids = array_values(array_filter($ids, self::isValidId(...)))) {
            return;
        }

        $query = $this->connection->createQueryBuilder()
            ->update($this->tableName)
            ->set('read_at', ':now')
            ->where('recipient_id = :recipient')
            ->andWhere('read_at IS NULL')
            ->setParameter('now', $this->now(), Types::DATETIME_IMMUTABLE)
            ->setParameter('recipient', $recipient->getInboxId());

        if (null !== $ids) {
            $query->andWhere('id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::INTEGER);
        }

        $query->executeStatement();
    }

    public function prune(\DateTimeInterface $readBefore): int
    {
        $readBefore = \DateTimeImmutable::createFromInterface($readBefore)->setTimezone(new \DateTimeZone('UTC'));

        return (int) $this->connection->executeStatement("DELETE FROM $this->tableName WHERE read_at < ?", [$readBefore], [Types::DATETIME_IMMUTABLE]);
    }

    /**
     * Creates the table, for the applications that do not manage it with Doctrine Migrations or the schema tool of the ORM.
     */
    public function createTable(): void
    {
        $schema = $this->configureSchema(new Schema(), $this->connection, static fn (): bool => true);

        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /**
     * Adds the table of the inbox to the schema of a connection, when that connection reaches the database of the inbox.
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

    private function createQueryBuilder(InboxRecipientInterface $recipient): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->from($this->tableName)
            ->where('recipient_id = :recipient')
            ->setParameter('recipient', $recipient->getInboxId());
    }

    /**
     * Some databases fail on a value that is not a number, or too big for the column.
     */
    private static function isValidId(string $id): bool
    {
        return 0 < (int) $id && $id === (string) (int) $id;
    }

    /**
     * Dates are stored in UTC, as the columns have no time zone.
     */
    private function now(): \DateTimeImmutable
    {
        return ($this->clock?->now() ?? \DateTimeImmutable::createFromTimestamp(time()))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): StoredInboxMessage
    {
        return new StoredInboxMessage(
            (string) $row['id'],
            $row['subject'],
            $row['content'],
            $row['importance'],
            $row['type'],
            $this->connection->convertToPHPValue($row['context'], Types::JSON),
            self::parseDate($row['created_at']),
            null === $row['read_at'] ? null : self::parseDate($row['read_at']),
        );
    }

    private static function parseDate(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Returns the type and the collation of the recipient ids, which must be compared by bytes so that "a" never matches "A".
     *
     * @return array{string, string|null}
     */
    private function getRecipientColumnType(): array
    {
        $platform = $this->connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof AbstractMySQLPlatform => [Types::BINARY, null],
            $platform instanceof SQLServerPlatform => [Types::STRING, 'Latin1_General_BIN2'],
            default => [Types::STRING, null],
        };
    }

    private function buildSchemaTable(): Table
    {
        [$recipientType, $recipientCollation] = $this->getRecipientColumnType();

        return Table::editor()
            ->setUnquotedName($this->tableName)
            ->addColumn(Column::editor()->setUnquotedName('id')->setTypeName(Types::BIGINT)->setAutoincrement(true)->setNotNull(true)->create())
            // MySQL 5.6 only supports 191 characters on an indexed column in utf8mb4 mode
            ->addColumn(Column::editor()->setUnquotedName('recipient_id')->setTypeName($recipientType)->setLength(190)->setCollation($recipientCollation)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('subject')->setTypeName(Types::TEXT)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('content')->setTypeName(Types::TEXT)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('importance')->setTypeName(Types::STRING)->setLength(190)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(190)->setNotNull(false)->create())
            ->addColumn(Column::editor()->setUnquotedName('context')->setTypeName(Types::JSON)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('read_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create())
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true))
            ->addIndex(Index::editor()->setUnquotedColumnNames('recipient_id', 'read_at'))
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     */
    private function configureSchemaTable(Table $table): void
    {
        [$recipientType, $recipientCollation] = $this->getRecipientColumnType();

        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        // MySQL 5.6 only supports 191 characters on an indexed column in utf8mb4 mode
        $table->addColumn('recipient_id', $recipientType, ['length' => 190, 'notnull' => true, 'platformOptions' => null === $recipientCollation ? [] : ['collation' => $recipientCollation]]);
        $table->addColumn('subject', Types::TEXT, ['notnull' => true]);
        $table->addColumn('content', Types::TEXT, ['notnull' => true]);
        $table->addColumn('importance', Types::STRING, ['length' => 190, 'notnull' => true]);
        $table->addColumn('type', Types::STRING, ['length' => 190, 'notnull' => false]);
        $table->addColumn('context', Types::JSON, ['notnull' => true]);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
        $table->addColumn('read_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true));
        $table->addIndex(['recipient_id', 'read_at']);
    }
}
