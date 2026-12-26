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
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * Requires a dedicated PostgreSQL connection and a durable history of all committed grants.
 * Read the decimal fencing token with $key->getState(PostgreSqlFencingStore::class) after acquisition.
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

    public function createTable(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE lock_generations (
                resource VARCHAR(64) PRIMARY KEY,
                generation BIGINT NOT NULL,
                owner_id VARCHAR(64),
                expires_at TIMESTAMPTZ
            )
            SQL);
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
        $token = $this->execute(<<<'SQL'
            INSERT INTO lock_generations AS l (resource, generation, owner_id, expires_at)
            VALUES (?, 1, ?, clock_timestamp() + ? * INTERVAL '1 second')
            ON CONFLICT (resource) DO UPDATE
            SET generation = l.generation + 1,
                owner_id = EXCLUDED.owner_id,
                expires_at = clock_timestamp() + ? * INTERVAL '1 second'
            WHERE l.owner_id IS NULL OR l.expires_at <= clock_timestamp()
            RETURNING generation::text
            SQL, [hash('sha256', $key), $owner, self::INITIAL_TTL, self::INITIAL_TTL]);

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
