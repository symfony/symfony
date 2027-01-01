<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Traits;

use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * @internal
 */
trait PdoTrait
{
    private const MAX_KEY_LENGTH = 255;

    private MarshallerInterface $marshaller;
    private \PDO $conn;
    private int $connCheckedAt = 0;
    private string $dsn;
    private string $driver;
    private string $serverVersion;
    private string $table = 'cache_items';
    private string $idCol = 'item_id';
    private string $dataCol = 'item_data';
    private string $lifetimeCol = 'item_lifetime';
    private string $timeCol = 'item_time';
    private ?string $username = null;
    private ?string $password = null;
    private array $connectionOptions = [];
    private string $namespace;
    private bool $useWal = false;

    private function init(#[\SensitiveParameter] \PDO|string $connOrDsn, string $namespace = '', int $defaultLifetime = 0, #[\SensitiveParameter] array $options = [], ?MarshallerInterface $marshaller = null): void
    {
        if (\is_string($connOrDsn) && str_contains($connOrDsn, '://')) {
            throw new InvalidArgumentException(\sprintf('Usage of Doctrine DBAL URL with "%s" is not supported. Use a PDO DSN or "%s" instead.', __CLASS__, DoctrineDbalAdapter::class));
        }

        if (isset($namespace[0]) && preg_match('#[^-+.A-Za-z0-9]#', $namespace, $match)) {
            throw new InvalidArgumentException(\sprintf('Namespace contains "%s" but only characters in [-+.A-Za-z0-9] are allowed.', $match[0]));
        }

        if ($connOrDsn instanceof \PDO) {
            if (\PDO::ERRMODE_EXCEPTION !== $connOrDsn->getAttribute(\PDO::ATTR_ERRMODE)) {
                throw new InvalidArgumentException(\sprintf('"%s" requires PDO error mode attribute be set to throw Exceptions (i.e. $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION)).', __CLASS__));
            }

            $this->conn = $connOrDsn;
        } else {
            $this->useWal = self::extractWalOption($connOrDsn);
            $this->dsn = $connOrDsn;
        }

        $this->maxIdLength = self::MAX_KEY_LENGTH;
        $this->table = $options['db_table'] ?? $this->table;
        $this->idCol = $options['db_id_col'] ?? $this->idCol;
        $this->dataCol = $options['db_data_col'] ?? $this->dataCol;
        $this->lifetimeCol = $options['db_lifetime_col'] ?? $this->lifetimeCol;
        $this->timeCol = $options['db_time_col'] ?? $this->timeCol;
        $this->username = $options['db_username'] ?? $this->username;
        $this->password = $options['db_password'] ?? $this->password;
        $this->connectionOptions = $options['db_connection_options'] ?? $this->connectionOptions;
        $this->namespace = $namespace;
        $this->marshaller = $marshaller ?? new DefaultMarshaller();

        parent::__construct($namespace, $defaultLifetime);
    }

    public static function createConnection(#[\SensitiveParameter] string $dsn, array $options = []): \PDO|string
    {
        if ($options['lazy'] ?? true) {
            return $dsn;
        }

        $useWal = self::extractWalOption($dsn);
        $pdo = new \PDO($dsn);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        if ($useWal) {
            self::enableWal($pdo);
        }

        return $pdo;
    }

    /**
     * @param bool $shutdown Whether the pool is being shut down
     */
    public function reset(/* bool $shutdown = false */): void
    {
        parent::reset(...\func_get_args());

        if (0 < \func_num_args() && func_get_arg(0) && isset($this->dsn)) {
            unset($this->conn);
        }
    }

    /**
     * Creates the table to store cache items which can be called once for setup.
     *
     * Cache IDs are saved in a column of maximum length 255. Cache data is
     * saved in a BLOB.
     *
     * @throws \PDOException    When the table already exists
     * @throws \DomainException When an unsupported PDO driver is used
     */
    private function createItemsTable(): void
    {
        $sql = match ($driver = $this->getDriver()) {
            // We use varbinary for the ID column because it prevents unwanted conversions:
            // - character set conversions between server and client
            // - trailing space removal
            // - case-insensitivity
            // - language processing like é == e
            'mysql' => "CREATE TABLE $this->table ($this->idCol VARBINARY(255) NOT NULL PRIMARY KEY, $this->dataCol MEDIUMBLOB NOT NULL, $this->lifetimeCol BIGINT UNSIGNED, $this->timeCol BIGINT UNSIGNED NOT NULL) ENGINE = InnoDB",
            'sqlite' => "CREATE TABLE $this->table ($this->idCol TEXT NOT NULL PRIMARY KEY, $this->dataCol BLOB NOT NULL, $this->lifetimeCol INTEGER, $this->timeCol INTEGER NOT NULL)",
            'pgsql' => "CREATE TABLE $this->table ($this->idCol VARCHAR(255) NOT NULL PRIMARY KEY, $this->dataCol BYTEA NOT NULL, $this->lifetimeCol BIGINT, $this->timeCol BIGINT NOT NULL)",
            'oci' => "CREATE TABLE $this->table ($this->idCol VARCHAR2(255) NOT NULL PRIMARY KEY, $this->dataCol BLOB NOT NULL, $this->lifetimeCol INTEGER, $this->timeCol INTEGER NOT NULL)",
            'sqlsrv' => "CREATE TABLE $this->table ($this->idCol VARCHAR(255) NOT NULL PRIMARY KEY, $this->dataCol VARBINARY(MAX) NOT NULL, $this->lifetimeCol BIGINT, $this->timeCol BIGINT NOT NULL)",
            default => throw new \DomainException(\sprintf('Creating the cache table is currently not implemented for PDO driver "%s".', $driver)),
        };

        $this->getConnection()->exec($sql);
    }

    protected function doFetch(array $ids): iterable
    {
        $connection = $this->getConnection();

        $now = time();
        $expired = [];

        $sql = str_pad('', (\count($ids) << 1) - 1, '?,');
        $sql = "SELECT $this->idCol, CASE WHEN $this->lifetimeCol IS NULL OR ".$this->compareLifetime('>', '?')." THEN $this->dataCol ELSE NULL END FROM $this->table WHERE $this->idCol IN ($sql)";
        $stmt = $connection->prepare($sql);
        $stmt->bindValue($i = 1, $now, \PDO::PARAM_INT);
        foreach ($ids as $id) {
            $stmt->bindValue(++$i, $id);
        }
        $result = $this->executeInSavepoint(static function () use ($stmt) {
            $stmt->execute();

            return $stmt->fetchAll(\PDO::FETCH_NUM);
        });

        foreach ($result as $row) {
            if (null === $row[1]) {
                $expired[] = $row[0];
            } else {
                yield $row[0] => $this->marshaller->unmarshall(\is_resource($row[1]) ? stream_get_contents($row[1]) : $row[1], $row[0]);
            }
        }

        if ($expired) {
            $sql = str_pad('', (\count($expired) << 1) - 1, '?,');
            $sql = "DELETE FROM $this->table WHERE ".$this->compareLifetime('<=', '?')." AND $this->idCol IN ($sql)";
            $stmt = $connection->prepare($sql);
            $stmt->bindValue($i = 1, $now, \PDO::PARAM_INT);
            foreach ($expired as $id) {
                $stmt->bindValue(++$i, $id);
            }
            $this->executeInSavepoint($stmt->execute(...));
        }
    }

    protected function doHave(string $id): bool
    {
        $connection = $this->getConnection();

        $sql = "SELECT 1 FROM $this->table WHERE $this->idCol = :id AND ($this->lifetimeCol IS NULL OR ".$this->compareLifetime('>', ':time').')';
        $stmt = $connection->prepare($sql);

        $stmt->bindValue(':id', $id);
        $stmt->bindValue(':time', time(), \PDO::PARAM_INT);

        return (bool) $this->executeInSavepoint(static function () use ($stmt) {
            $stmt->execute();

            return $stmt->fetchColumn();
        });
    }

    protected function doSave(array $values, int $lifetime): array|bool
    {
        if (!$values = $this->marshaller->marshall($values, $failed)) {
            return $failed;
        }

        $conn = $this->getConnection();

        $driver = $this->getDriver();
        $insertSql = "INSERT INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, :data, :lifetime, :time)";

        switch (true) {
            case 'mysql' === $driver:
                $sql = $insertSql." ON DUPLICATE KEY UPDATE $this->dataCol = VALUES($this->dataCol), $this->lifetimeCol = VALUES($this->lifetimeCol), $this->timeCol = VALUES($this->timeCol)";
                break;
            case 'oci' === $driver:
                // DUAL is Oracle specific dummy table
                $sql = "MERGE INTO $this->table USING DUAL ON ($this->idCol = ?) ".
                    "WHEN NOT MATCHED THEN INSERT ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (?, ?, ?, ?) ".
                    "WHEN MATCHED THEN UPDATE SET $this->dataCol = ?, $this->lifetimeCol = ?, $this->timeCol = ?";
                break;
            case 'sqlsrv' === $driver && version_compare($this->getServerVersion(), '10', '>='):
                // MERGE is only available since SQL Server 2008 and must be terminated by semicolon
                // It also requires HOLDLOCK according to http://weblogs.sqlteam.com/dang/archive/2009/01/31/UPSERT-Race-Condition-With-MERGE.aspx
                $sql = "MERGE INTO $this->table WITH (HOLDLOCK) USING (SELECT 1 AS dummy) AS src ON ($this->idCol = ?) ".
                    "WHEN NOT MATCHED THEN INSERT ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (?, ?, ?, ?) ".
                    "WHEN MATCHED THEN UPDATE SET $this->dataCol = ?, $this->lifetimeCol = ?, $this->timeCol = ?;";
                break;
            case 'sqlite' === $driver:
                $sql = 'INSERT OR REPLACE'.substr($insertSql, 6);
                break;
            case 'pgsql' === $driver && version_compare($this->getServerVersion(), '9.5', '>='):
                $sql = $insertSql." ON CONFLICT ($this->idCol) DO UPDATE SET ($this->dataCol, $this->lifetimeCol, $this->timeCol) = (EXCLUDED.$this->dataCol, EXCLUDED.$this->lifetimeCol, EXCLUDED.$this->timeCol)";
                break;
            default:
                $driver = null;
                $sql = "UPDATE $this->table SET $this->dataCol = :data, $this->lifetimeCol = :lifetime, $this->timeCol = :time WHERE $this->idCol = :id";
                break;
        }

        $now = time();
        $lifetime = $lifetime ?: null;

        $stmt = $this->prepareStatementWithFallback($sql, function () {
            $this->createItemsTable();
        });

        // $id and $data are defined later in the loop. Binding is done by reference, values are read on execution.
        if ('sqlsrv' === $driver || 'oci' === $driver) {
            $stmt->bindParam(1, $id);
            $stmt->bindParam(2, $id);
            $stmt->bindParam(3, $data, \PDO::PARAM_LOB);
            $stmt->bindValue(4, $lifetime, \PDO::PARAM_INT);
            $stmt->bindValue(5, $now, \PDO::PARAM_INT);
            $stmt->bindParam(6, $data, \PDO::PARAM_LOB);
            $stmt->bindValue(7, $lifetime, \PDO::PARAM_INT);
            $stmt->bindValue(8, $now, \PDO::PARAM_INT);
        } else {
            $stmt->bindParam(':id', $id);
            $stmt->bindParam(':data', $data, \PDO::PARAM_LOB);
            $stmt->bindValue(':lifetime', $lifetime, \PDO::PARAM_INT);
            $stmt->bindValue(':time', $now, \PDO::PARAM_INT);
        }
        if (null === $driver) {
            $insertStmt = $conn->prepare($insertSql);

            $insertStmt->bindParam(':id', $id);
            $insertStmt->bindParam(':data', $data, \PDO::PARAM_LOB);
            $insertStmt->bindValue(':lifetime', $lifetime, \PDO::PARAM_INT);
            $insertStmt->bindValue(':time', $now, \PDO::PARAM_INT);
        }

        if ('sqlsrv' === $driver) {
            $dataStream = fopen('php://memory', 'r+');
        }
        foreach ($values as $id => $data) {
            if ('sqlsrv' === $driver) {
                rewind($dataStream);
                fwrite($dataStream, $data);
                ftruncate($dataStream, \strlen($data));
                rewind($dataStream);
                $data = $dataStream;
            }
            $this->executeStatementWithFallback($stmt, function () {
                $this->createItemsTable();
            });

            if (null === $driver && !$stmt->rowCount()) {
                try {
                    $insertStmt->execute();
                } catch (\PDOException) {
                    // A concurrent write won, let it be
                }
            }
        }

        return $failed;
    }

    protected function doClear(string $namespace): bool
    {
        $conn = $this->getConnection();

        if ('' === $namespace) {
            // In a transaction, TRUNCATE would commit it on MySQL, or lock the table until its end on PostgreSQL
            if ('sqlite' === $this->getDriver() || $conn->inTransaction()) {
                $sql = "DELETE FROM $this->table";
            } else {
                $sql = "TRUNCATE TABLE $this->table";
            }
            $params = [];
        } elseif ('sqlite' === $this->getDriver()) {
            $sql = "DELETE FROM $this->table WHERE instr($this->idCol, ?) = 1";
            $params = [$namespace];
        } else {
            // SQL Server also treats [ as a wildcard, while Oracle rejects an escape character followed by it
            $namespace = preg_replace('sqlsrv' === $this->getDriver() ? '/[!%_[]/' : '/[!%_]/', '!$0', $namespace);
            $sql = "DELETE FROM $this->table WHERE $this->idCol LIKE ? ESCAPE '!'";
            $params = [$namespace.'%'];
        }

        try {
            if ($params) {
                $this->executeInSavepoint(static fn () => $conn->prepare($sql)->execute($params));
            } else {
                $this->executeInSavepoint(static fn () => $conn->exec($sql));
            }
        } catch (\PDOException $e) {
            if (!$this->isTableMissing($e)) {
                throw $e;
            }
        }

        return true;
    }

    protected function doDelete(array $ids): bool
    {
        $sql = str_pad('', (\count($ids) << 1) - 1, '?,');
        $sql = "DELETE FROM $this->table WHERE $this->idCol IN ($sql)";
        try {
            $stmt = $this->getConnection()->prepare($sql);
            $this->executeInSavepoint(static fn () => $stmt->execute(array_values($ids)));
        } catch (\PDOException $e) {
            if (!$this->isTableMissing($e)) {
                throw $e;
            }
        }

        return true;
    }

    /**
     * @internal
     */
    protected function getId(mixed $key, ?string $namespace = null): string
    {
        if ('pgsql' !== $this->getDriver()) {
            return parent::getId($key, $namespace);
        }

        if (str_contains($key, "\0") || str_contains($key, '%') || !preg_match('//u', $key)) {
            $key = rawurlencode($key);
        }

        return parent::getId($key, $namespace);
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
            $conn = new \PDO($this->dsn, $this->username, $this->password, $this->connectionOptions);
            $conn->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            if ($this->useWal) {
                self::enableWal($conn);
            }
            $this->conn = $conn;
            $this->connCheckedAt = time();
        }

        return $this->conn;
    }

    private function getDriver(): string
    {
        return $this->driver ??= $this->getConnection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    private function getServerVersion(): string
    {
        return $this->serverVersion ??= $this->getConnection()->getAttribute(\PDO::ATTR_SERVER_VERSION);
    }

    /**
     * Subtracting avoids overflowing 32-bit integer columns, but MySQL fails when an unsigned subtraction is negative.
     */
    private function compareLifetime(string $operator, string $now): string
    {
        if ('mysql' === $this->getDriver()) {
            return "$this->lifetimeCol + $this->timeCol $operator $now";
        }

        return "$this->lifetimeCol $operator $now - $this->timeCol";
    }

    private function isTableMissing(\PDOException $exception): bool
    {
        $driver = $this->getDriver();
        [$sqlState, $code] = $exception->errorInfo ?? [null, $exception->getCode()];

        return match ($driver) {
            'pgsql' => '42P01' === $sqlState,
            'sqlite' => str_contains($exception->getMessage(), 'no such table:'),
            'oci' => 942 === $code,
            'sqlsrv' => \in_array($code, [208, 4701], true),
            'mysql' => 1146 === $code,
            default => false,
        };
    }

    public function prune(): bool
    {
        $deleteSql = "DELETE FROM $this->table WHERE ".$this->compareLifetime('<=', ':time');

        if ('' !== $this->namespace) {
            $deleteSql .= " AND $this->idCol LIKE :namespace";
        }

        $connection = $this->getConnection();

        try {
            $delete = $connection->prepare($deleteSql);
        } catch (\PDOException $e) {
            return $this->isTableMissing($e);
        }
        $delete->bindValue(':time', time(), \PDO::PARAM_INT);

        if ('' !== $this->namespace) {
            $delete->bindValue(':namespace', \sprintf('%s%%', $this->namespace), \PDO::PARAM_STR);
        }
        try {
            return $this->executeInSavepoint($delete->execute(...));
        } catch (\PDOException $e) {
            return $this->isTableMissing($e);
        }
    }

    private function prepareStatementWithFallback(string $query, \Closure $createTable): \PDOStatement
    {
        $driver = $this->getDriver();
        $conn = $this->getConnection();

        try {
            return $conn->prepare($query);
        } catch (\PDOException $e) {
            if ($this->isTableMissing($e) && (!$conn->inTransaction() || \in_array($driver, ['pgsql', 'sqlite', 'sqlsrv'], true))) {
                $createTable();
            }

            return $conn->prepare($query);
        }
    }

    private function executeStatementWithFallback(\PDOStatement $statement, \Closure $createTable): void
    {
        $driver = $this->getDriver();
        $conn = $this->getConnection();

        try {
            $this->executeInSavepoint($statement->execute(...));
        } catch (\PDOException $e) {
            if ($this->isTableMissing($e) && (!$conn->inTransaction() || \in_array($driver, ['pgsql', 'sqlite', 'sqlsrv'], true))) {
                $createTable();
            }

            $this->executeInSavepoint($statement->execute(...));
        }
    }

    /**
     * Runs the callback in a savepoint when a transaction is active, since a failed statement aborts the whole transaction on PostgreSQL.
     */
    private function executeInSavepoint(\Closure $execute): mixed
    {
        $conn = $this->getConnection();

        if ('pgsql' !== $this->getDriver() || !$conn->inTransaction()) {
            return $execute();
        }

        $conn->exec('SAVEPOINT cache_save');

        try {
            $result = $execute();
        } catch (\PDOException $e) {
            $conn->exec('ROLLBACK TO SAVEPOINT cache_save');

            throw $e;
        }

        $conn->exec('RELEASE SAVEPOINT cache_save');

        return $result;
    }

    private static function extractWalOption(string &$dsn): bool
    {
        if (!str_starts_with($dsn, 'sqlite:') || false === $question = strpos($dsn, '?')) {
            return false;
        }

        $fragment = strpos($dsn, '#', $question);
        $query = false === $fragment ? substr($dsn, $question + 1) : substr($dsn, $question + 1, $fragment - $question - 1);
        $parts = explode('&', $query);
        $wal = null;

        foreach ($parts as $i => $part) {
            if ('wal' !== $part && !str_starts_with($part, 'wal=')) {
                continue;
            }
            if (null !== $wal) {
                throw new InvalidArgumentException('Invalid SQLite DSN: parameter "wal" must be specified only once.');
            }

            $value = substr($part, 4);
            $wal = '' !== $value ? filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) : null;
            if (null === $wal) {
                throw new InvalidArgumentException('Invalid SQLite DSN: parameter "wal" must be a boolean.');
            }
            unset($parts[$i]);
        }

        if (null === $wal) {
            return false;
        }

        $dsn = substr($dsn, 0, $question).($parts ? '?'.implode('&', $parts) : '').(false === $fragment ? '' : substr($dsn, $fragment));

        return $wal;
    }

    private static function enableWal(\PDO $conn): void
    {
        if ('wal' !== $conn->query('PRAGMA journal_mode=WAL')->fetchColumn()) {
            throw new InvalidArgumentException('SQLite WAL mode could not be enabled.');
        }

        $conn->exec('PRAGMA synchronous=NORMAL');
    }
}
