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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaEditor;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * PostgreSqlFencingStore gives a token to each owner of a lock, always greater than the tokens of the previous owners.
 *
 * It requires a dedicated connection. The table keeps one row per resource forever, because a deleted row restarts the tokens of its resource from 1.
 */
final class PostgreSqlFencingStore implements PersistingStoreInterface
{
    private const INITIAL_TTL = 300;
    private const OWNER = self::class.':owner';

    public function __construct(
        #[\SensitiveParameter] private \PDO|Connection|string $connection,
    ) {
        if (\is_string($connection) && preg_match('#^postgres(?:ql)?://|^pgsql://#', $connection)) {
            if (!class_exists(DriverManager::class)) {
                throw new InvalidArgumentException('Failed to parse the DSN. Try running "composer require doctrine/dbal".');
            }

            $parser = new DsnParser(['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']);
            $this->connection = DriverManager::getConnection($parser->parse($connection));
        } elseif ((\is_string($connection) && !str_starts_with($connection, 'pgsql:')) || ($connection instanceof \PDO && 'pgsql' !== $connection->getAttribute(\PDO::ATTR_DRIVER_NAME))) {
            throw new InvalidArgumentException('Fencing requires a PostgreSQL connection.');
        }
    }

    /**
     * Returns the token as a decimal string, or null when the lock isn't acquired. This doesn't check if the lock has expired.
     */
    public static function getToken(Key $key): ?string
    {
        return $key->hasState(self::class) ? $key->getState(self::class) : null;
    }

    /**
     * @internal
     */
    public function configureSchema(Schema $schema, \Closure $isSameDatabase): Schema
    {
        if ($schema->hasTable('lock_generations') || !$isSameDatabase($this->execute(...))) {
            return $schema;
        }

        $primaryKey = new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('resource'))], true);
        // DBAL's default TIMESTAMP(0) would round fractional lease durations.
        $table = Table::editor()
            ->setUnquotedName('lock_generations')
            ->addColumn(Column::editor()->setUnquotedName('resource')->setTypeName('string')->setLength(64)->create())
            ->addColumn(Column::editor()->setUnquotedName('generation')->setTypeName('bigint')->create())
            ->addColumn(Column::editor()->setUnquotedName('owner_id')->setTypeName('string')->setLength(64)->setNotNull(false)->create())
            ->addColumn(Column::editor()->setUnquotedName('expires_at')->setTypeName('datetimetz')->setNotNull(false)->setColumnDefinition('TIMESTAMPTZ')->create())
            ->addPrimaryKeyConstraint($primaryKey)
            ->create();

        if (class_exists(SchemaEditor::class)) {
            return $schema->edit()->addTable($table)->create();
        }

        // Before DBAL 4.5, Schema has no public API for adding an existing table.
        \Closure::bind(static function () use ($schema, $table): void {
            $schema->_addTable($table);
        }, null, Schema::class)();

        return $schema;
    }

    public function createTable(): void
    {
        try {
            $this->execute(<<<'SQL'
                CREATE TABLE IF NOT EXISTS lock_generations (
                    resource VARCHAR(64) PRIMARY KEY,
                    generation BIGINT NOT NULL,
                    owner_id VARCHAR(64),
                    expires_at TIMESTAMPTZ
                )
                SQL);
        } catch (UniqueConstraintViolationException|\PDOException $e) {
            // "IF NOT EXISTS" doesn't prevent this error when another process creates the table at the same time
            if ($e instanceof \PDOException && '23505' !== $e->getCode()) {
                throw $e;
            }
        }
    }

    public function save(Key $key): void
    {
        if ($key->hasState(self::OWNER)) {
            try {
                $this->putOffExpiration($key, self::INITIAL_TTL);

                return;
            } catch (LockConflictedException) {
                // A new grant after expiration must advance the generation.
            }
        }

        $key->reduceLifetime(self::INITIAL_TTL);
        $owner = bin2hex(random_bytes(32));
        $sql = <<<'SQL'
            INSERT INTO lock_generations AS l (resource, generation, owner_id, expires_at)
            VALUES (?, 1, ?, clock_timestamp() + ? * INTERVAL '1 second')
            ON CONFLICT (resource) DO UPDATE
            SET generation = l.generation + 1,
                owner_id = EXCLUDED.owner_id,
                expires_at = clock_timestamp() + ? * INTERVAL '1 second'
            WHERE l.owner_id IS NULL OR l.expires_at <= clock_timestamp()
            RETURNING generation::text
            SQL;
        $parameters = [hash('sha256', $key), $owner, self::INITIAL_TTL, self::INITIAL_TTL];

        try {
            $token = $this->execute($sql, $parameters);
        } catch (TableNotFoundException|\PDOException $e) {
            if ($e instanceof \PDOException && '42P01' !== $e->getCode()) {
                throw $e;
            }

            $this->createTable();
            $token = $this->execute($sql, $parameters);
        }

        if (false === $token) {
            throw new LockConflictedException();
        }

        $key->setState(self::OWNER, $owner);
        $key->setState(self::class, $token);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        if (!is_finite($ttl) || $ttl < 0.000001) {
            throw new InvalidTtlException('The lifetime must be finite and at least one microsecond.');
        }

        $key->reduceLifetime($ttl);
        if (!$key->hasState(self::OWNER) || false === $this->execute(<<<'SQL'
            UPDATE lock_generations SET expires_at = clock_timestamp() + ? * INTERVAL '1 second'
            WHERE resource = ? AND owner_id = ? AND generation = ? AND expires_at > clock_timestamp()
            RETURNING 1
            SQL, [$ttl, ...$this->ownerParameters($key)])) {
            $key->removeState(self::OWNER);
            $key->removeState(self::class);

            throw new LockConflictedException();
        }
    }

    public function exists(Key $key): bool
    {
        return $key->hasState(self::OWNER) && false !== $this->execute(<<<'SQL'
            SELECT 1 FROM lock_generations
            WHERE resource = ? AND owner_id = ? AND generation = ? AND expires_at > clock_timestamp()
            SQL, $this->ownerParameters($key));
    }

    public function delete(Key $key): void
    {
        if (!$key->hasState(self::OWNER)) {
            return;
        }

        // Keep the generation so that a later owner cannot reuse a token.
        $this->execute(<<<'SQL'
            UPDATE lock_generations SET owner_id = NULL, expires_at = NULL
            WHERE resource = ? AND owner_id = ? AND generation = ?
            SQL, $this->ownerParameters($key));
        $key->removeState(self::OWNER);
        $key->removeState(self::class);
    }

    private function ownerParameters(Key $key): array
    {
        return [hash('sha256', $key), $key->getState(self::OWNER), $key->getState(self::class)];
    }

    private function execute(string $sql, array $parameters = []): mixed
    {
        if (\is_string($this->connection)) {
            $this->connection = new \PDO($this->connection);
        }

        if ($this->connection instanceof Connection) {
            if ($this->connection instanceof PrimaryReadReplicaConnection) {
                $this->connection->ensureConnectedToPrimary();
            }
            if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                throw new InvalidArgumentException('Fencing requires a PostgreSQL connection.');
            }
            $native = $this->connection->getNativeConnection();
            if (!$this->connection->isAutoCommit() || $this->connection->isTransactionActive() || ($native instanceof \PDO && $native->inTransaction())) {
                throw new \LogicException('Fencing requires an autocommit connection.');
            }

            $statement = $this->connection->executeQuery($sql, $parameters);

            return $statement->columnCount() ? $statement->fetchOne() : false;
        }

        if ($this->connection->inTransaction() || \PDO::ERRMODE_EXCEPTION !== $this->connection->getAttribute(\PDO::ATTR_ERRMODE)) {
            throw new \LogicException('Fencing requires an autocommit connection with PDO exceptions enabled.');
        }

        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->columnCount() ? $statement->fetchColumn() : false;
    }
}
