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

use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockExpiredException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * PdoStore is a PersistingStoreInterface implementation using a PDO connection.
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
class PdoStore implements PersistingStoreInterface
{
    use DatabaseTableTrait;
    use ExpiringStoreTrait;

    private \PDO $conn;
    private int $connCheckedAt = 0;
    private string $dsn;
    private string $driver;
    private ?string $username = null;
    private ?string $password = null;
    private array $connectionOptions = [];

    /**
     * You can either pass an existing database connection as PDO instance
     * or a DSN string that will be used to lazy-connect to the database
     * when the lock is actually used.
     *
     * List of available options:
     *  * db_table: The name of the table [default: lock_keys]
     *  * db_id_col: The column where to store the lock key [default: key_id]
     *  * db_token_col: The column where to store the lock token [default: key_token]
     *  * db_expiration_col: The column where to store the expiration [default: key_expiration]
     *  * db_username: The username when lazy-connect [default: '']
     *  * db_password: The password when lazy-connect [default: '']
     *  * db_connection_options: An array of driver-specific connection options [default: []]
     *
     * @param array $options       An associative array of options
     * @param float $gcProbability Probability expressed as floating number between 0 and 1 to clean old locks
     * @param int   $initialTtl    The expiration delay of locks in seconds
     *
     * @throws InvalidArgumentException When first argument is not PDO nor Connection nor string
     * @throws InvalidArgumentException When PDO error mode is not PDO::ERRMODE_EXCEPTION
     * @throws InvalidArgumentException When the initial ttl is not valid
     */
    public function __construct(#[\SensitiveParameter] \PDO|string $connOrDsn, #[\SensitiveParameter] array $options = [], float $gcProbability = 0.01, int $initialTtl = 300)
    {
        $this->init($options, $gcProbability, $initialTtl);

        if ($connOrDsn instanceof \PDO) {
            if (\PDO::ERRMODE_EXCEPTION !== $connOrDsn->getAttribute(\PDO::ATTR_ERRMODE)) {
                throw new InvalidArgumentException(\sprintf('"%s" requires PDO error mode attribute be set to throw Exceptions (i.e. $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION)).', __METHOD__));
            }

            $this->conn = $connOrDsn;
        } else {
            $this->dsn = $connOrDsn;
        }

        $this->username = $options['db_username'] ?? $this->username;
        $this->password = $options['db_password'] ?? $this->password;
        $this->connectionOptions = $options['db_connection_options'] ?? $this->connectionOptions;
    }

    public function save(Key $key): void
    {
        $key->reduceLifetime($this->initialTtl);

        if ('pgsql' === $this->getDriver()) {
            $this->doSavePostgres($key);
        } else {
            $this->doSave($key);
        }

        $this->randomlyPrune();
        $this->checkNotExpired($key);
    }

    private function doSave(Key $key): void
    {
        $sql = "INSERT INTO $this->table ($this->idCol, $this->tokenCol, $this->expirationCol) VALUES (:id, :token, {$this->getExpirationStatement($this->initialTtl)})";
        $conn = $this->getConnection();
        // Read first, since a deadlock can end the transaction
        $inTransaction = $conn->inTransaction();

        try {
            $stmt = $conn->prepare($sql);
        } catch (\PDOException $e) {
            if ($this->isTableMissing($e) && (!$conn->inTransaction() || \in_array($this->getDriver(), ['sqlite', 'sqlsrv'], true))) {
                $this->createMissingTable();
            }
            $stmt = $conn->prepare($sql);
        }

        $stmt->bindValue(':id', $this->getKeyName($key));
        $stmt->bindValue(':token', $this->getUniqueToken($key));

        try {
            $stmt->execute();
        } catch (\PDOException $e) {
            if ($this->isTableMissing($e) && (!$conn->inTransaction() || \in_array($this->getDriver(), ['sqlite', 'sqlsrv'], true))) {
                $this->createMissingTable();

                try {
                    $stmt->execute();
                } catch (\PDOException) {
                    $this->saveExisting($key, $inTransaction);
                }
            } else {
                // the lock is already acquired. It could be us. Let's try to put off.
                $this->saveExisting($key, $inTransaction);
            }
        }
    }

    /**
     * Takes over the existing row after a failed INSERT.
     */
    private function saveExisting(Key $key, bool $inTransaction): void
    {
        try {
            $this->updateExpiration($key, $this->initialTtl, true);
        } catch (\PDOException $e) {
            // The deadlock comes from other processes competing for the key. If it rolled back a transaction of the caller, the caller has to know.
            if ($inTransaction || '40001' !== ($e->errorInfo[0] ?? null)) {
                throw $e;
            }

            throw new LockConflictedException('', 0, $e);
        }
    }

    /**
     * On PostgreSQL a constraint violation aborts the surrounding transaction (SQLSTATE 25P02), so
     * the legacy "try INSERT, catch, fall back to UPDATE" path turns a benign lock contention into
     * a fatal error for any caller wrapped in a transaction. Using atomic INSERT ... ON CONFLICT
     * keeps the conflict resolution server-side and never raises, preserving the outer transaction.
     */
    private function doSavePostgres(Key $key): void
    {
        $now = $this->getCurrentTimestampStatement();
        $sql = "INSERT INTO $this->table ($this->idCol, $this->tokenCol, $this->expirationCol) VALUES (:id, :token, {$this->getExpirationStatement($this->initialTtl)})"
            ." ON CONFLICT ($this->idCol) DO UPDATE SET $this->tokenCol = EXCLUDED.$this->tokenCol, $this->expirationCol = EXCLUDED.$this->expirationCol"
            ." WHERE $this->table.$this->tokenCol = EXCLUDED.$this->tokenCol OR $this->table.$this->expirationCol <= $now";

        $id = $this->getKeyName($key);
        $token = $this->getUniqueToken($key);

        try {
            $stmt = $this->executeInSavepoint($sql, $id, $token);
        } catch (\PDOException $e) {
            if (!$this->isTableMissing($e)) {
                throw $e;
            }
            // PostgreSQL supports DDL inside a transaction, so we can always create the table.
            $this->createMissingTable();
            $stmt = $this->executeInSavepoint($sql, $id, $token);
        }

        if (0 === $stmt->rowCount()) {
            throw new LockConflictedException();
        }
    }

    /**
     * @throws LockExpiredException
     * @throws LockConflictedException
     * @throws \PDOException
     */
    public function putOffExpiration(Key $key, float $ttl): void
    {
        if ($ttl < 1) {
            throw new InvalidTtlException(\sprintf('"%s()" expects a TTL greater or equals to 1 second. Got "%s".', __METHOD__, $ttl));
        }

        if (!$key->hasState(__CLASS__)) {
            throw new LockConflictedException();
        }

        $this->updateExpiration($key, $ttl, false);
    }

    public function delete(Key $key): void
    {
        if (!$key->hasState(__CLASS__)) {
            return;
        }

        $sql = "DELETE FROM $this->table WHERE $this->idCol = :id AND $this->tokenCol = :token";
        $stmt = $this->getConnection()->prepare($sql);

        $stmt->bindValue(':id', $this->getKeyName($key));
        $stmt->bindValue(':token', $this->getUniqueToken($key));
        $stmt->execute();
    }

    public function exists(Key $key): bool
    {
        if (!$key->hasState(__CLASS__)) {
            return false;
        }

        $sql = "SELECT 1 FROM $this->table WHERE $this->idCol = :id AND $this->tokenCol = :token AND $this->expirationCol > {$this->getCurrentTimestampStatement()}";
        $stmt = $this->getConnection()->prepare($sql);

        $stmt->bindValue(':id', $this->getKeyName($key));
        $stmt->bindValue(':token', $this->getUniqueToken($key));
        $result = $stmt->execute();

        return (bool) (\is_object($result) ? $result->fetchOne() : $stmt->fetchColumn());
    }

    private function getConnection(): \PDO
    {
        // The server can end the connection of a long-running process, so check the one that was opened here at most once per second
        if (isset($this->conn, $this->dsn) && $this->connCheckedAt < $now = time()) {
            $this->connCheckedAt = $now;

            try {
                @$this->conn->query('oci' === $this->getDriver() ? 'SELECT 1 FROM DUAL' : 'SELECT 1');
            } catch (\PDOException) {
                unset($this->conn);
            }
        }

        if (!isset($this->conn)) {
            $this->conn = new \PDO($this->dsn, $this->username, $this->password, $this->connectionOptions);
            $this->conn->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $this->connCheckedAt = time();
        }

        return $this->conn;
    }

    /**
     * Creates the table to store lock keys which can be called once for setup.
     *
     * @throws \PDOException    When the table already exists
     * @throws \DomainException When an unsupported PDO driver is used
     */
    public function createTable(): void
    {
        $sql = match ($driver = $this->getDriver()) {
            'mysql' => "CREATE TABLE $this->table ($this->idCol VARCHAR(64) NOT NULL PRIMARY KEY, $this->tokenCol VARCHAR(44) NOT NULL, $this->expirationCol INTEGER UNSIGNED NOT NULL) ENGINE = InnoDB",
            'sqlite' => "CREATE TABLE $this->table ($this->idCol TEXT NOT NULL PRIMARY KEY, $this->tokenCol TEXT NOT NULL, $this->expirationCol INTEGER)",
            'pgsql' => "CREATE TABLE $this->table ($this->idCol VARCHAR(64) NOT NULL PRIMARY KEY, $this->tokenCol VARCHAR(64) NOT NULL, $this->expirationCol INTEGER)",
            'oci' => "CREATE TABLE $this->table ($this->idCol VARCHAR2(64) NOT NULL PRIMARY KEY, $this->tokenCol VARCHAR2(64) NOT NULL, $this->expirationCol INTEGER)",
            'sqlsrv' => "CREATE TABLE $this->table ($this->idCol VARCHAR(64) NOT NULL PRIMARY KEY, $this->tokenCol VARCHAR(64) NOT NULL, $this->expirationCol INTEGER)",
            default => throw new \DomainException(\sprintf('Creating the lock table is currently not implemented for platform "%s".', $driver)),
        };

        $this->getConnection()->exec($sql);
    }

    /**
     * Closes the connection created from a DSN.
     */
    public function close(): void
    {
        if (isset($this->dsn)) {
            unset($this->conn);
        }
    }

    /**
     * Cleans up the table by removing all expired locks.
     */
    private function prune(): void
    {
        $sql = "DELETE FROM $this->table WHERE $this->expirationCol <= {$this->getCurrentTimestampStatement()}";
        $conn = $this->getConnection();
        // Read first, since a failed statement can end the transaction on SQLite
        $inTransaction = $conn->inTransaction();

        try {
            $conn->exec($sql);
        } catch (\PDOException $e) {
            // The key is already committed, unless a transaction is open
            if ($inTransaction) {
                throw $e;
            }
        }
    }

    private function getDriver(): string
    {
        return $this->driver ??= $this->getConnection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Provides an SQL expression to compute the expiration time of a lock.
     *
     * The value is rounded up where the database stores it as an integer, so that the lock doesn't expire before its key.
     */
    private function getExpirationStatement(int|float $ttl): string
    {
        $expiration = "{$this->getCurrentTimestampStatement()} + $ttl";

        return match ($this->getDriver()) {
            'mysql', 'pgsql', 'oci' => "CEIL($expiration)",
            'sqlsrv' => "CEILING($expiration)",
            default => $expiration,
        };
    }

    /**
     * Provides an SQL function to get the current timestamp regarding the current connection's driver.
     */
    private function getCurrentTimestampStatement(): string
    {
        return match ($this->getDriver()) {
            // NOW() is in the session time zone, so UNIX_TIMESTAMP(NOW(6)) jumps by an hour when DST ends
            'mysql' => 'UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1e6',
            'sqlite' => "(julianday('now') - 2440587.5) * 86400.0",
            // NOW() is the time the transaction started, not the time of the statement
            'pgsql' => 'CAST(EXTRACT(epoch FROM statement_timestamp()) AS DOUBLE PRECISION)',
            'oci' => "(TRUNC(systimestamp AT TIME ZONE 'UTC', 'MI') - DATE '1970-01-01') * 86400 + EXTRACT(SECOND FROM systimestamp)",
            'sqlsrv' => "CAST(DATEDIFF_BIG(ms, '1970-01-01', SYSUTCDATETIME()) AS FLOAT) / 1000.0",
            default => (new \DateTimeImmutable())->format('U.u'),
        };
    }

    private function createMissingTable(): void
    {
        try {
            $this->createTable();
        } catch (\PDOException $e) {
            $conn = $this->getConnection();
            if ($conn->inTransaction()) {
                throw $e;
            }

            try {
                $conn->query("SELECT 1 FROM $this->table WHERE 1 = 0");
            } catch (\PDOException) {
                throw $e;
            }
        }
    }

    private function isTableMissing(\PDOException $exception): bool
    {
        $driver = $this->getDriver();
        [$sqlState, $code] = $exception->errorInfo ?? [null, $exception->getCode()];

        return match ($driver) {
            'pgsql' => '42P01' === $sqlState,
            'sqlite' => str_contains($exception->getMessage(), 'no such table:'),
            'oci' => 942 === $code,
            'sqlsrv' => 208 === $code,
            'mysql' => 1146 === $code,
            default => false,
        };
    }

    /**
     * Runs the statement in a savepoint when a transaction is active, since a failed statement aborts the whole transaction on PostgreSQL.
     */
    private function executeInSavepoint(string $sql, string $id, string $token): \PDOStatement
    {
        $conn = $this->getConnection();

        if ($savepoint = $conn->inTransaction()) {
            $conn->exec('SAVEPOINT lock_save');
        }

        try {
            $stmt = $conn->prepare($sql);
            $stmt->bindValue(':id', $id);
            $stmt->bindValue(':token', $token);
            $stmt->execute();
        } catch (\PDOException $e) {
            if ($savepoint) {
                $conn->exec('ROLLBACK TO SAVEPOINT lock_save');
            }

            throw $e;
        }

        if ($savepoint) {
            $conn->exec('RELEASE SAVEPOINT lock_save');
        }

        return $stmt;
    }

    private function updateExpiration(Key $key, float $ttl, bool $acquiring): void
    {
        $key->reduceLifetime($ttl);

        // Refreshing must not take over the expired row of another owner, only a new acquisition can
        $condition = $acquiring ? " OR $this->expirationCol <= {$this->getCurrentTimestampStatement()}" : '';
        $sql = "UPDATE $this->table SET $this->expirationCol = {$this->getExpirationStatement($ttl)}, $this->tokenCol = :token1 WHERE $this->idCol = :id AND ($this->tokenCol = :token2$condition)";
        $stmt = $this->getConnection()->prepare($sql);

        $uniqueToken = $this->getUniqueToken($key);
        $stmt->bindValue(':id', $this->getKeyName($key));
        $stmt->bindValue(':token1', $uniqueToken);
        $stmt->bindValue(':token2', $uniqueToken);
        $result = $stmt->execute();

        // If this method is called twice in the same second, the row wouldn't be updated. We have to call exists to know if we are the owner
        if (!(\is_object($result) ? $result : $stmt)->rowCount() && !$this->exists($key)) {
            throw new LockConflictedException();
        }

        $this->checkNotExpired($key);
    }
}
