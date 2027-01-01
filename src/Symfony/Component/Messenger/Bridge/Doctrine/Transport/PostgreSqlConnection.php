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

use Doctrine\DBAL\Connection as DBALConnection;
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
    /**
     * Whether the queues that are read were notified, by table.
     *
     * PostgreSQL sends a notification once per session, so the transports that share a connection have to share what they read.
     *
     * @var \WeakMap<DBALConnection, array<array<bool>>>
     */
    private static \WeakMap $notifiedQueues;

    private bool $listening = false;
    private ?\WeakReference $listeningConnection = null;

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

        // closing the connection ends the LISTEN, the previous statement started a new one
        if (!$this->listening || $nativeConnection !== $this->listeningConnection?->get()) {
            $this->listening = true;
            $this->listeningConnection = \WeakReference::create($nativeConnection);

            // Let libpq detect a disconnect before starting another transaction.
            if ($nativeConnection instanceof \PgSql\Connection && !pg_consume_input($nativeConnection)) {
                return null;
            }

            // A message sent between the empty poll and LISTEN has no notification for this connection.
            if (null !== $message = parent::get()) {
                return $message;
            }
        }

        if (
            !$this->isNotified($nativeConnection)
            // delayed messages
            && (microtime(true) * 1000 - $this->queueEmptiedAt < $this->configuration['check_delayed_interval'])
        ) {
            usleep(1000);

            return null;
        }

        return parent::get();
    }

    /**
     * @param \PDO|\PgSql\Connection $nativeConnection
     */
    private function isNotified(object $nativeConnection): bool
    {
        self::$notifiedQueues ??= new \WeakMap();
        $notifiedQueues = self::$notifiedQueues[$this->driverConnection] ?? [];
        $tableName = $this->configuration['table_name'];
        $queueName = $this->configuration['queue_name'];
        $timeoutMs = ($notifiedQueues[$tableName][$queueName] ??= false) ? 0 : $this->configuration['get_notify_timeout'];

        while (false !== $notification = match (true) {
            $nativeConnection instanceof \PgSql\Connection => $this->getPgSqlNotification($nativeConnection, $timeoutMs),
            \PHP_VERSION_ID >= 80400 => $nativeConnection->getNotify(\PDO::FETCH_ASSOC, $timeoutMs),
            default => $nativeConnection->pgsqlGetNotify(\PDO::FETCH_ASSOC, $timeoutMs),
        }) {
            $timeoutMs = 0;
            // PDO doesn't return the payload when it is empty
            $payload = $notification['payload'] ?? '';
            if (isset($notifiedQueues[$notification['message']][$payload])) {
                $notifiedQueues[$notification['message']][$payload] = true;
            }
        }

        $isNotified = $notifiedQueues[$tableName][$queueName];
        $notifiedQueues[$tableName][$queueName] = false;
        self::$notifiedQueues[$this->driverConnection] = $notifiedQueues;

        return $isNotified;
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
