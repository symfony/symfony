<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Store;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockExpiredException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * DbalStore is a PersistingStoreInterface implementation using a Doctrine DBAL connection.
 *
 * Lock metadata are stored in a table. You can use createTable() to initialize
 * a correctly defined table.
 *
 * CAUTION: This store relies on all client and server nodes to have
 * synchronized clocks for lock expiry to occur at the correct time.
 * To ensure locks don't expire prematurely; the TTLs should be set with enough
 * extra time to account for any clock drift between nodes.
 *
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class DoctrineDbalStore implements PersistingStoreInterface
{
    use DatabaseTableTrait;
    use ExpiringStoreTrait;

    private Connection $conn;

    /**
     * List of available options:
     *  * db_table: The name of the table [default: lock_keys]
     *  * db_id_col: The column where to store the lock key [default: key_id]
     *  * db_token_col: The column where to store the lock token [default: key_token]
     *  * db_expiration_col: The column where to store the expiration [default: key_expiration].
     *
     * @param Connection|string $connOrUrl     A DBAL Connection instance or Doctrine URL
     * @param array             $options       An associative array of options
     * @param float             $gcProbability Probability expressed as floating number between 0 and 1 to clean old locks
     * @param int               $initialTtl    The expiration delay of locks in seconds
     *
     * @throws InvalidArgumentException When namespace contains invalid characters
     * @throws InvalidArgumentException When the initial ttl is not valid
     */
    public function __construct(#[\SensitiveParameter] Connection|string $connOrUrl, array $options = [], float $gcProbability = 0.01, int $initialTtl = 300)
    {
        $this->init($options, $gcProbability, $initialTtl);

        if ($connOrUrl instanceof Connection) {
            $this->conn = $connOrUrl;
        } else {
            if (!class_exists(DriverManager::class)) {
                throw new InvalidArgumentException('Failed to parse the DSN. Try running "composer require doctrine/dbal".');
            }
            $params = (new DsnParser([
                'db2' => 'ibm_db2',
                'mssql' => 'pdo_sqlsrv',
                'mysql' => 'pdo_mysql',
                'mysql2' => 'pdo_mysql',
                'postgres' => 'pdo_pgsql',
                'postgresql' => 'pdo_pgsql',
                'pgsql' => 'pdo_pgsql',
                'sqlite' => 'pdo_sqlite',
                'sqlite3' => 'pdo_sqlite',
            ]))->parse($connOrUrl);

            $config = new Configuration();
            $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

            $this->conn = DriverManager::getConnection($params, $config);
        }
    }

    public function save(Key $key): void
    {
        $key->reduceLifetime($this->initialTtl);

        $platform = $this->conn->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            $this->doSavePostgres($key);
        } else {
            $this->doSave($key);
        }

        $this->randomlyPrune();
        $this->checkNotExpired($key);
    }

    private function doSave(Key $key): void
    {
        $sql = "INSERT INTO $this->table ($this->idCol, $this->tokenCol, $this->expirationCol) VALUES (?, ?, {$this->getExpirationStatement($this->initialTtl)})";
        // Read first, since a deadlock can end the transaction
        $inTransaction = $this->conn->isTransactionActive();

        try {
            $this->retryOnLostConnection(fn () => $this->conn->executeStatement($sql, [
                $this->getHashedKey($key),
                $this->getUniqueToken($key),
            ], [
                ParameterType::STRING,
                ParameterType::STRING,
            ]));
        } catch (ConnectionLost $e) {
            throw $e;
        } catch (TableNotFoundException) {
            if (!$this->conn->isTransactionActive() || $this->platformSupportsTableCreationInTransaction()) {
                $this->createMissingTable();
            }

            try {
                $this->conn->executeStatement($sql, [
                    $this->getHashedKey($key),
                    $this->getUniqueToken($key),
                ], [
                    ParameterType::STRING,
                    ParameterType::STRING,
                ]);
            } catch (DBALException) {
                $this->saveExisting($key, $inTransaction);
            }
        } catch (DBALException) {
            // the lock is already acquired. It could be us. Let's try to put off.
            $this->saveExisting($key, $inTransaction);
        }
    }

    /**
     * Takes over the existing row after a failed INSERT.
     */
    private function saveExisting(Key $key, bool $inTransaction): void
    {
        try {
            $this->updateExpiration($key, $this->initialTtl, true);
        } catch (DeadlockException $e) {
            // The deadlock comes from other processes competing for the key. If it rolled back a transaction of the caller, the caller has to know.
            if ($inTransaction) {
                throw $e;
            }

            throw new LockConflictedException('', 0, $e);
        }
    }

    /**
     * On PostgreSQL a constraint violation aborts the surrounding transaction (SQLSTATE 25P02), so
     * the legacy "try INSERT, catch, fall back to UPDATE" path turns a benign lock contention into
     * a fatal error for any caller wrapped in a transaction (Messenger doctrine_transaction
     * middleware, functional tests using DAMADoctrineTestBundle, ...). Using atomic
     * INSERT ... ON CONFLICT keeps the conflict resolution server-side and never raises,
     * preserving the outer transaction.
     */
    private function doSavePostgres(Key $key): void
    {
        $now = $this->getCurrentTimestampStatement();
        $sql = "INSERT INTO $this->table ($this->idCol, $this->tokenCol, $this->expirationCol) VALUES (?, ?, {$this->getExpirationStatement($this->initialTtl)})"
            ." ON CONFLICT ($this->idCol) DO UPDATE SET $this->tokenCol = EXCLUDED.$this->tokenCol, $this->expirationCol = EXCLUDED.$this->expirationCol"
            ." WHERE $this->table.$this->tokenCol = EXCLUDED.$this->tokenCol OR $this->table.$this->expirationCol <= $now";

        $params = [
            $this->getHashedKey($key),
            $this->getUniqueToken($key),
        ];
        $types = [
            ParameterType::STRING,
            ParameterType::STRING,
        ];

        try {
            $rows = $this->retryOnLostConnection(fn () => $this->executeInSavepoint($sql, $params, $types));
        } catch (TableNotFoundException) {
            // PostgreSQL supports DDL inside a transaction, so we can always create the table.
            $this->createMissingTable();
            $rows = $this->executeInSavepoint($sql, $params, $types);
        }

        if (0 === $rows) {
            throw new LockConflictedException();
        }
    }

    /**
     * @throws LockExpiredException
     * @throws LockConflictedException
     * @throws DBALException
     */
    public function putOffExpiration(Key $key, $ttl): void
    {
        if ($ttl < 1) {
            throw new InvalidTtlException(\sprintf('"%s()" expects a TTL greater or equals to 1 second. Got "%s".', __METHOD__, $ttl));
        }

        $this->updateExpiration($key, (float) $ttl, false);
    }

    public function delete(Key $key): void
    {
        $this->retryOnLostConnection(fn () => $this->conn->delete($this->table, [
            $this->idCol => $this->getHashedKey($key),
            $this->tokenCol => $this->getUniqueToken($key),
        ]));
    }

    public function exists(Key $key): bool
    {
        $sql = "SELECT 1 FROM $this->table WHERE $this->idCol = ? AND $this->tokenCol = ? AND $this->expirationCol > {$this->getCurrentTimestampStatement()}";
        $result = $this->retryOnLostConnection(fn () => $this->conn->fetchOne($sql, [
            $this->getHashedKey($key),
            $this->getUniqueToken($key),
        ], [
            ParameterType::STRING,
            ParameterType::STRING,
        ]));

        return (bool) $result;
    }

    /**
     * Creates the table to store lock keys which can be called once for setup.
     *
     * @throws DBALException When the table already exists
     */
    public function createTable(): void
    {
        $initialSchema = new Schema();
        $schema = $this->configureSchema($initialSchema, static fn () => true) ?? $initialSchema;

        foreach ($schema->toSql($this->conn->getDatabasePlatform()) as $sql) {
            $this->conn->executeStatement($sql);
        }
    }

    /**
     * Adds the Table to the Schema if it doesn't exist.
     *
     * @return Schema The (possibly new) schema with the table added
     */
    public function configureSchema(Schema $schema, \Closure $isSameDatabase)
    {
        if ($schema->hasTable($this->table)) {
            return $schema;
        }

        if (!$isSameDatabase($this->conn->executeStatement(...))) {
            return $schema;
        }

        if (method_exists($schema, 'edit')) {
            return $schema->edit()->addTable($this->buildSchemaTable())->create();
        }

        $this->configureSchemaTable($schema->createTable($this->table));

        return $schema;
    }

    private function buildSchemaTable(): Table
    {
        return Table::editor()
            ->setUnquotedName($this->table)
            ->addColumn(Column::editor()->setUnquotedName($this->idCol)->setTypeName('string')->setLength(64)->create())
            ->addColumn(Column::editor()->setUnquotedName($this->tokenCol)->setTypeName('string')->setLength(44)->create())
            ->addColumn(Column::editor()->setUnquotedName($this->expirationCol)->setTypeName('integer')->setUnsigned(true)->create())
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted($this->idCol))], true))
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     */
    private function configureSchemaTable(Table $table): void
    {
        $table->addColumn($this->idCol, 'string', ['length' => 64]);
        $table->addColumn($this->tokenCol, 'string', ['length' => 44]);
        $table->addColumn($this->expirationCol, 'integer', ['unsigned' => true]);

        if (class_exists(PrimaryKeyConstraint::class)) {
            $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted($this->idCol))], true));
        } else {
            $table->setPrimaryKey([$this->idCol]);
        }
    }

    /**
     * Cleans up the table by removing all expired locks.
     */
    private function prune(): void
    {
        $sql = "DELETE FROM $this->table WHERE $this->expirationCol <= {$this->getCurrentTimestampStatement()}";
        // Read first, since DBAL forgets the transaction when the connection is lost
        $inTransaction = $this->conn->isTransactionActive();

        try {
            $this->conn->executeStatement($sql);
        } catch (DBALException $e) {
            // The key is already committed, unless a transaction is open
            if ($inTransaction) {
                throw $e;
            }
        }
    }

    /**
     * Provides an SQL expression to compute the expiration time of a lock.
     *
     * The value is rounded up where the database stores it as an integer, so that the lock doesn't expire before its key.
     */
    private function getExpirationStatement(int|float|string $ttl): string
    {
        $expiration = "{$this->getCurrentTimestampStatement()} + $ttl";
        $platform = $this->conn->getDatabasePlatform();

        return match (true) {
            $platform instanceof AbstractMySQLPlatform,
            $platform instanceof PostgreSQLPlatform,
            $platform instanceof OraclePlatform => "CEIL($expiration)",
            $platform instanceof SQLServerPlatform => "CEILING($expiration)",
            default => $expiration,
        };
    }

    /**
     * Provides an SQL function to get the current timestamp regarding the current connection's driver.
     */
    private function getCurrentTimestampStatement(): string
    {
        $platform = $this->conn->getDatabasePlatform();

        if (interface_exists(Exception::class)) {
            // DBAL 4+
            $sqlitePlatformClass = 'Doctrine\DBAL\Platforms\SQLitePlatform';
        } else {
            $sqlitePlatformClass = 'Doctrine\DBAL\Platforms\SqlitePlatform';
        }

        return match (true) {
            // NOW() is in the session time zone, so UNIX_TIMESTAMP(NOW(6)) jumps by an hour when DST ends
            $platform instanceof AbstractMySQLPlatform => 'UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1e6',
            $platform instanceof $sqlitePlatformClass => "(julianday('now') - 2440587.5) * 86400.0",
            // NOW() is the time the transaction started, not the time of the statement
            $platform instanceof PostgreSQLPlatform => 'CAST(EXTRACT(epoch FROM statement_timestamp()) AS DOUBLE PRECISION)',
            $platform instanceof OraclePlatform => "(TRUNC(systimestamp AT TIME ZONE 'UTC', 'MI') - DATE '1970-01-01') * 86400 + EXTRACT(SECOND FROM systimestamp)",
            $platform instanceof SQLServerPlatform => "CAST(DATEDIFF_BIG(ms, '1970-01-01', SYSUTCDATETIME()) AS FLOAT) / 1000.0",
            default => (new \DateTimeImmutable())->format('U.u'),
        };
    }

    private function createMissingTable(): void
    {
        try {
            $this->createTable();
        } catch (DBALException $e) {
            if ($this->conn->isTransactionActive()) {
                throw $e;
            }

            try {
                $this->conn->executeQuery("SELECT 1 FROM $this->table WHERE 1 = 0")->free();
            } catch (DBALException) {
                throw $e;
            }
        }
    }

    /**
     * Checks whether current platform supports table creation within transaction.
     */
    private function platformSupportsTableCreationInTransaction(): bool
    {
        $platform = $this->conn->getDatabasePlatform();

        if (interface_exists(Exception::class)) {
            // DBAL 4+
            $sqlitePlatformClass = 'Doctrine\DBAL\Platforms\SQLitePlatform';
        } else {
            $sqlitePlatformClass = 'Doctrine\DBAL\Platforms\SqlitePlatform';
        }

        return match (true) {
            $platform instanceof PostgreSQLPlatform,
            $platform instanceof $sqlitePlatformClass,
            $platform instanceof SQLServerPlatform => true,
            default => false,
        };
    }

    /**
     * Runs the statement again when the server ended the connection, e.g. while a worker was idle: DBAL closes it, so the second run opens a new one.
     */
    private function retryOnLostConnection(\Closure $statement): mixed
    {
        $inTransaction = $this->conn->isTransactionActive();

        try {
            return $statement();
        } catch (ConnectionLost $e) {
            // The transaction of the caller is lost too, so the caller has to know
            if ($inTransaction) {
                throw $e;
            }
        }

        // A new connection would read from a replica
        if ($this->conn instanceof PrimaryReadReplicaConnection) {
            $this->conn->ensureConnectedToPrimary();
        }

        return $statement();
    }

    /**
     * Runs the statement in a savepoint when a transaction is active, since a failed statement aborts the whole transaction on PostgreSQL.
     */
    private function executeInSavepoint(string $sql, array $params, array $types): int
    {
        if (!$this->conn->isTransactionActive()) {
            return (int) $this->conn->executeStatement($sql, $params, $types);
        }

        $this->conn->createSavepoint('lock_save');

        try {
            $rows = (int) $this->conn->executeStatement($sql, $params, $types);
        } catch (\Throwable $e) {
            $this->conn->rollbackSavepoint('lock_save');

            throw $e;
        }

        $this->conn->releaseSavepoint('lock_save');

        return $rows;
    }

    private function updateExpiration(Key $key, float $ttl, bool $acquiring): void
    {
        $key->reduceLifetime($ttl);

        // Refreshing must not take over the expired row of another owner, only a new acquisition can
        $condition = $acquiring ? " OR $this->expirationCol <= {$this->getCurrentTimestampStatement()}" : '';
        $sql = "UPDATE $this->table SET $this->expirationCol = {$this->getExpirationStatement($ttl)}, $this->tokenCol = ? WHERE $this->idCol = ? AND ($this->tokenCol = ?$condition)";
        $uniqueToken = $this->getUniqueToken($key);

        $result = $this->retryOnLostConnection(fn () => $this->conn->executeQuery($sql, [
            $uniqueToken,
            $this->getHashedKey($key),
            $uniqueToken,
        ], [
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::STRING,
        ]));

        // If this method is called twice in the same second, the row wouldn't be updated. We have to call exists to know if we are the owner
        if (!$result->rowCount() && !$this->exists($key)) {
            throw new LockConflictedException();
        }

        $this->checkNotExpired($key);
    }
}
