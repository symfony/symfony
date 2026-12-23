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
use Symfony\Component\Lock\Exception\LockExpiredException;
use Symfony\Component\Lock\FencedLock;

/**
 * Requires a dedicated PostgreSQL connection and a durable history of all committed grants.
 */
final class PostgreSqlFencingStore
{
    public function __construct(
        private readonly \PDO $connection,
    ) {
        if ('pgsql' !== $connection->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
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

    /**
     * Returns null if the resource is busy. The lifetime is expressed in seconds.
     */
    public function tryAcquire(string $resource, float $ttl): ?FencedLock
    {
        if (!is_finite($ttl) || $ttl < 0.000001) {
            throw new InvalidTtlException('The lifetime must be finite and at least one microsecond.');
        }

        $key = hash('sha256', $resource);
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
            SQL, [$key, $owner, $ttl, $ttl])->fetchColumn();

        if (false === $token) {
            return null;
        }

        return new FencedLock($token, function () use ($key, $owner, $token, $ttl) {
            $updated = $this->execute(<<<'SQL'
                UPDATE lock_generations SET expires_at = clock_timestamp() + ? * INTERVAL '1 second'
                WHERE resource = ? AND owner_id = ? AND generation = ? AND expires_at > clock_timestamp()
                SQL, [$ttl, $key, $owner, $token]);

            if (!$updated->rowCount()) {
                throw new LockExpiredException('The fenced lock is no longer held.');
            }
        }, function () use ($key, $owner, $token) {
            // Keep the generation so that a later owner cannot reuse a token.
            $this->execute(<<<'SQL'
                UPDATE lock_generations SET owner_id = NULL, expires_at = NULL
                WHERE resource = ? AND owner_id = ? AND generation = ?
                SQL, [$key, $owner, $token]);
        });
    }

    private function execute(string $sql, array $parameters = []): \PDOStatement
    {
        if ($this->connection->inTransaction() || \PDO::ERRMODE_EXCEPTION !== $this->connection->getAttribute(\PDO::ATTR_ERRMODE)) {
            throw new \LogicException('Fencing requires an autocommit connection with PDO exceptions enabled.');
        }

        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }
}
