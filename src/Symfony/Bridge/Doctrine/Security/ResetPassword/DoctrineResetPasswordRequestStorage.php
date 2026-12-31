<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Security\ResetPassword;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequest;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;

/**
 * Stores the reset password requests in a database table.
 *
 * Doctrine Migrations and the "doctrine:schema:*" commands create the table when the ORM is used.
 * Otherwise, you need the following table in your database:
 *
 *     CREATE TABLE reset_password_token (
 *         selector        VARCHAR(32)  NOT NULL PRIMARY KEY,
 *         manager         VARCHAR(255) NOT NULL,
 *         user_identifier VARCHAR(255) NOT NULL,
 *         hashed_token    VARCHAR(255) NOT NULL,
 *         requested_at    BIGINT       NOT NULL,
 *         expires_at      BIGINT       NOT NULL
 *     );
 *     CREATE INDEX reset_password_token_user_idx ON reset_password_token (user_identifier);
 *     CREATE INDEX reset_password_token_expiry_idx ON reset_password_token (expires_at);
 */
final class DoctrineResetPasswordRequestStorage implements ResetPasswordRequestStorageInterface
{
    private const TABLE = 'reset_password_token';
    private const COLUMNS = ['selector', 'user_identifier', 'hashed_token', 'requested_at', 'expires_at'];

    /**
     * The number of seconds the expired requests are kept for.
     */
    private const RETENTION = 7 * 86400;

    /**
     * @param string $manager The name of the token manager that uses this storage: managers share the table, but not their requests
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $manager = 'default',
    ) {
    }

    public function save(ResetPasswordRequest $request): bool
    {
        try {
            // in an open transaction, this creates a savepoint: PostgreSQL would otherwise refuse the queries that follow a duplicate
            $this->connection->transactional(fn () => $this->connection->insert(self::TABLE, [
                'selector' => $request->selector,
                'manager' => $this->manager,
                'user_identifier' => $request->userIdentifier,
                'hashed_token' => $request->hash,
                'requested_at' => $request->requestedAt,
                'expires_at' => $request->expiresAt,
            ], [
                'requested_at' => ParameterType::INTEGER,
                'expires_at' => ParameterType::INTEGER,
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $this->removeExpired($request->requestedAt - self::RETENTION);

        return true;
    }

    public function find(string $selector): ?ResetPasswordRequest
    {
        return $this->findOneBy('selector', $selector);
    }

    public function findLatest(string $userIdentifier): ?ResetPasswordRequest
    {
        return $this->findOneBy('user_identifier', $userIdentifier);
    }

    public function removeAll(string $userIdentifier): void
    {
        $this->connection->delete(self::TABLE, ['manager' => $this->manager, 'user_identifier' => $userIdentifier]);
    }

    /**
     * Adds the table to the schema of a connection, when that connection reaches the database of this storage.
     *
     * @param \Closure(\Closure(string): mixed): bool $isSameDatabase
     *
     * @param-immediately-invoked-callable $isSameDatabase
     */
    public function configureSchema(Schema $schema, Connection $forConnection, \Closure $isSameDatabase): Schema
    {
        if ($schema->hasTable(self::TABLE)) {
            return $schema;
        }

        if ($forConnection !== $this->connection && !$isSameDatabase($this->connection->executeStatement(...))) {
            return $schema;
        }

        if (method_exists($schema, 'edit')) {
            return $schema->edit()->addTable($this->buildSchemaTable())->create();
        }

        $this->configureSchemaTable($schema->createTable(self::TABLE));

        return $schema;
    }

    /**
     * Removes the requests one by one: on MySQL, removing a range also locks the requests that parallel transactions are adding, and ends in a deadlock.
     */
    private function removeExpired(int $before): void
    {
        $selectors = $this->connection->createQueryBuilder()
            ->select('selector')
            ->from(self::TABLE)
            ->where('expires_at < :before')
            ->setParameter('before', $before, ParameterType::INTEGER)
            ->orderBy('selector')
            ->fetchFirstColumn();

        foreach ($selectors as $selector) {
            $this->connection->delete(self::TABLE, ['selector' => $selector]);
        }
    }

    private function findOneBy(string $column, string $value): ?ResetPasswordRequest
    {
        // fetching numeric because column name casing depends on platform, eg. Oracle converts all not quoted names to uppercase
        $row = $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from(self::TABLE)
            ->where($column.' = :value')
            ->andWhere('manager = :manager')
            ->setParameter('value', $value)
            ->setParameter('manager', $this->manager)
            ->orderBy('requested_at', 'DESC')
            ->setMaxResults(1)
            ->fetchNumeric();

        if (!$row) {
            return null;
        }

        [$selector, $userIdentifier, $hash, $requestedAt, $expiresAt] = $row;

        return new ResetPasswordRequest($selector, $userIdentifier, $hash, (int) $requestedAt, (int) $expiresAt);
    }

    private function buildSchemaTable(): Table
    {
        return Table::editor()
            ->setUnquotedName(self::TABLE)
            ->addColumn(Column::editor()->setUnquotedName('selector')->setTypeName(Types::STRING)->setLength(32)->create())
            ->addColumn(Column::editor()->setUnquotedName('manager')->setTypeName(Types::STRING)->setLength(255)->create())
            ->addColumn(Column::editor()->setUnquotedName('user_identifier')->setTypeName(Types::STRING)->setLength(255)->create())
            ->addColumn(Column::editor()->setUnquotedName('hashed_token')->setTypeName(Types::STRING)->setLength(255)->create())
            ->addColumn(Column::editor()->setUnquotedName('requested_at')->setTypeName(Types::BIGINT)->create())
            ->addColumn(Column::editor()->setUnquotedName('expires_at')->setTypeName(Types::BIGINT)->create())
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('selector'))], true))
            ->addIndex(Index::editor()->setUnquotedName(self::TABLE.'_user_idx')->setUnquotedColumnNames('user_identifier'))
            ->addIndex(Index::editor()->setUnquotedName(self::TABLE.'_expiry_idx')->setUnquotedColumnNames('expires_at'))
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     */
    private function configureSchemaTable(Table $table): void
    {
        $table->addColumn('selector', Types::STRING, ['length' => 32]);
        $table->addColumn('manager', Types::STRING, ['length' => 255]);
        $table->addColumn('user_identifier', Types::STRING, ['length' => 255]);
        $table->addColumn('hashed_token', Types::STRING, ['length' => 255]);
        $table->addColumn('requested_at', Types::BIGINT);
        $table->addColumn('expires_at', Types::BIGINT);
        $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('selector'))], true));
        $table->addIndex(['user_identifier'], self::TABLE.'_user_idx');
        $table->addIndex(['expires_at'], self::TABLE.'_expiry_idx');
    }
}
