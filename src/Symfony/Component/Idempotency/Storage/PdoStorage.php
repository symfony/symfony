<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Storage;

use Symfony\Component\Idempotency\IdempotencyState;

/**
 * @experimental
 */
final class PdoStorage implements StorageInterface
{
    public function __construct(private readonly \PDO $connection)
    {
        if ('sqlite' !== $connection->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
            throw new \InvalidArgumentException('This prototype requires a dedicated SQLite connection.');
        }
    }

    public function setup(): void
    {
        $this->checkConnection();
        $this->connection->exec('CREATE TABLE IF NOT EXISTS idempotency (
            id TEXT PRIMARY KEY NOT NULL,
            version TEXT NOT NULL,
            fingerprint TEXT,
            state TEXT NOT NULL,
            deadline REAL,
            result TEXT
        )');
    }

    public function read(string $id): ?Record
    {
        $this->checkConnection();
        $statement = $this->connection->prepare('SELECT version, fingerprint, state, deadline, result FROM idempotency WHERE id = ?');
        $statement->execute([$id]);
        if (!$row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            return null;
        }

        return new Record($row['version'], $row['fingerprint'], IdempotencyState::from($row['state']), null === $row['deadline'] ? null : (float) $row['deadline'], $row['result']);
    }

    public function compareAndSwap(string $id, ?string $version, Record $replacement): bool
    {
        $this->checkConnection();
        $values = [$replacement->version, $replacement->fingerprint, $replacement->state->value, null === $replacement->deadline ? null : \sprintf('%.17H', $replacement->deadline), $replacement->result, $id];

        if (null === $version) {
            $statement = $this->connection->prepare('INSERT INTO idempotency (version, fingerprint, state, deadline, result, id) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (id) DO NOTHING');
        } else {
            $statement = $this->connection->prepare('UPDATE idempotency SET version = ?, fingerprint = ?, state = ?, deadline = ?, result = ? WHERE id = ? AND version = ?');
            $values[] = $version;
        }
        $statement->execute($values);

        return 1 === $statement->rowCount();
    }

    private function checkConnection(): void
    {
        if ($this->connection->inTransaction() || \PDO::ERRMODE_EXCEPTION !== $this->connection->getAttribute(\PDO::ATTR_ERRMODE)) {
            throw new \LogicException('The idempotency store requires autocommit and exception mode.');
        }
    }
}
