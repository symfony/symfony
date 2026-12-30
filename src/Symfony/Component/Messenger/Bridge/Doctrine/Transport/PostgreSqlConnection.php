<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Transport;

use Doctrine\DBAL\Exception as DBALException;

/**
 * Uses PostgreSQL LISTEN/NOTIFY to push messages to workers.
 *
 * If you do not want to use the LISTEN mechanism, set the `use_notify` option to `false` when calling DoctrineTransportFactory::createTransport.
 *
 * @internal
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
final class PostgreSqlConnection extends Connection
{
    private bool $listening = false;

    /**
     * * check_delayed_interval: The interval to check for delayed messages, in milliseconds. Set to 0 to disable checks. Default: 60000 (1 minute)
     * * get_notify_timeout: The length of time to wait for a response when calling PDO::pgsqlGetNotify (or Pdo\Pgsql::getNotify on PHP 8.4+), in milliseconds. Default: 0.
     */
    protected const DEFAULT_OPTIONS = parent::DEFAULT_OPTIONS + [
        'check_delayed_interval' => 60000,
        'get_notify_timeout' => 0,
    ];

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    public function __destruct()
    {
        try {
            $this->unlisten();
        } catch (DBALException|\Error) {
            // a broken or closed connection does not keep its LISTEN
        }
    }

    public function isListening(): bool
    {
        return $this->listening;
    }

    public function reset(): void
    {
        parent::reset();
        $this->unlisten();
    }

    public function get(): ?array
    {
        if (null === $this->queueEmptiedAt) {
            return parent::get();
        }

        // This is secure because the table name must be a valid identifier:
        // https://www.postgresql.org/docs/current/sql-syntax-lexical.html#SQL-SYNTAX-IDENTIFIERS
        $this->executeStatement(\sprintf('LISTEN "%s"', $this->configuration['table_name']));

        /** @var \PDO|\PgSql\Connection $nativeConnection */
        $nativeConnection = $this->driverConnection->getNativeConnection();

        if (!$this->listening) {
            $this->listening = true;

            // Let libpq detect a disconnect before starting another transaction.
            if ($nativeConnection instanceof \PgSql\Connection && !pg_consume_input($nativeConnection)) {
                return null;
            }

            // A message sent between the empty poll and LISTEN has no notification for this connection.
            if (null !== $message = parent::get()) {
                return $message;
            }
        }

        $notification = match (true) {
            $nativeConnection instanceof \PgSql\Connection => $this->getPgSqlNotification($nativeConnection, $this->configuration['get_notify_timeout']),
            \PHP_VERSION_ID >= 80400 => $nativeConnection->getNotify(\PDO::FETCH_ASSOC, $this->configuration['get_notify_timeout']),
            default => $nativeConnection->pgsqlGetNotify(\PDO::FETCH_ASSOC, $this->configuration['get_notify_timeout']),
        };
        if (
            // no notifications, or for another table or queue
            (false === $notification || $notification['message'] !== $this->configuration['table_name'] || $notification['payload'] !== $this->configuration['queue_name'])
            // delayed messages
            && (microtime(true) * 1000 - $this->queueEmptiedAt < $this->configuration['check_delayed_interval'])
        ) {
            usleep(1000);

            return null;
        }

        return parent::get();
    }

    private function unlisten(): void
    {
        if (!$this->listening) {
            return;
        }

        $this->listening = false;

        // when the connection is closed, its LISTEN is gone too: do not reconnect just to UNLISTEN
        if ($this->driverConnection->isConnected()) {
            $this->executeStatement(\sprintf('UNLISTEN "%s"', $this->configuration['table_name']));
        }
    }

    /**
     * @return array{message: string, pid: int, payload: string}|false
     */
    private function getPgSqlNotification(\PgSql\Connection $connection, int $timeoutMs): array|false
    {
        if (false !== $notification = pg_get_notify($connection, \PGSQL_ASSOC)) {
            return $notification;
        }

        // stream_select() throws a ValueError on the socket of a connection that libpq already dropped
        if (\PGSQL_CONNECTION_OK !== pg_connection_status($connection) || false === $socket = pg_socket($connection)) {
            return false;
        }

        $read = [$socket];
        $write = $except = null;
        // A signal interrupts the wait with a warning: the worker handles the signal right after
        @stream_select($read, $write, $except, intdiv($timeoutMs, 1000), $timeoutMs % 1000 * 1000);

        return pg_get_notify($connection, \PGSQL_ASSOC);
    }
}
