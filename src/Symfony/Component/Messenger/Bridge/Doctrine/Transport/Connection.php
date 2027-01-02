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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection as DBALConnection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Query\ForUpdate\ConflictResolutionMode;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\NamedObject;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Satag\DoctrineFirebirdDriver\Platforms\FirebirdPlatform;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 *
 * @author Vincent Touzet <vincent.touzet@gmail.com>
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Herberto Graca <herberto.graca@gmail.com>
 * @author Alexander Malyk <shu.rick.ifmo@gmail.com>
 */
class Connection implements ResetInterface
{
    private const ORACLE_SEQUENCES_SUFFIX = '_seq';
    private const INSERT_TYPES = [Types::STRING, Types::STRING, Types::STRING, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE];
    // 500 parameters per statement, below the limit of every platform (2100 on SQL Server, 999 on SQLite before 3.32)
    private const MAX_BATCH_ROWS = 100;
    // PostgreSQL accepts 65535 parameters per statement
    private const POSTGRESQL_MAX_BATCH_ROWS = 1000;
    // keeps the statements of a batch below the packet size limit of the server
    private const MAX_BATCH_SIZE = 1048576;
    private const LISTING_BATCH_SIZE = 100;
    protected const TABLE_OPTION_NAME = '_symfony_messenger_table_name';

    protected const DEFAULT_OPTIONS = [
        'table_name' => 'messenger_messages',
        'queue_name' => 'default',
        'redeliver_timeout' => 3600,
        'auto_setup' => true,
    ];

    protected ?float $queueEmptiedAt = null;

    private bool $autoSetup;

    /**
     * The "delivered_at" this connection wrote for the messages it delivered and that were not acknowledged, rejected nor released since, by id.
     *
     * A message whose "delivered_at" changed since was delivered again, e.g. to another worker after the redeliver timeout.
     *
     * @var array<string, \DateTimeImmutable>
     */
    private array $deliveredAt = [];

    /**
     * Constructor.
     *
     * Available options:
     *
     * * table_name: name of the table
     * * connection: name of the Doctrine's entity manager
     * * queue_name: name of the queue
     * * redeliver_timeout: Timeout before redeliver messages still in handling state (i.e: delivered_at is not null and message is still in table). Default: 3600
     * * auto_setup: Whether the table should be created automatically during send / get. Default: true
     */
    public function __construct(
        protected array $configuration,
        protected DBALConnection $driverConnection,
    ) {
        $this->configuration = array_replace_recursive(static::DEFAULT_OPTIONS, $configuration);
        $this->autoSetup = $this->configuration['auto_setup'];
    }

    public function reset(): void
    {
        $this->queueEmptiedAt = null;
    }

    /**
     * Checks that the database still answers, and closes the DBAL connection when it does not.
     *
     * DBAL only closes the connection by itself on errors it reports as ConnectionLost.
     * After any other loss, every query fails on the dead connection until it is closed. The next query then opens a fresh one.
     *
     * @return bool Whether the connection was lost and has been closed
     */
    public function closeIfDisconnected(): bool
    {
        try {
            $this->driverConnection->executeQuery($this->driverConnection->getDatabasePlatform()->getDummySelectSQL());

            return false;
        } catch (DBALException) {
            $this->driverConnection->close();

            return true;
        }
    }

    public function getConfiguration(): array
    {
        return $this->configuration;
    }

    public static function buildConfiguration(#[\SensitiveParameter] string $dsn, array $options = []): array
    {
        if (false === $params = parse_url($dsn)) {
            throw new InvalidArgumentException('The given Doctrine Messenger DSN is invalid.');
        }

        $query = [];
        if (isset($params['query'])) {
            parse_str($params['query'], $query);
        }

        $configuration = ['connection' => $params['host']];
        $configuration += $query + $options + static::DEFAULT_OPTIONS;

        foreach (static::DEFAULT_OPTIONS as $k => $v) {
            $configuration[$k] = match (\gettype($v)) {
                'integer' => filter_var($configuration[$k], \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Doctrine Messenger transport must be an integer.', $k)),
                'boolean' => filter_var($configuration[$k], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Doctrine Messenger transport must be a boolean.', $k)),
                default => $configuration[$k],
            };
        }

        // check for extra keys in options
        $optionsExtraKeys = array_diff(array_keys($options), array_keys(static::DEFAULT_OPTIONS));
        if (0 < \count($optionsExtraKeys)) {
            throw new InvalidArgumentException(\sprintf('Unknown option found: [%s]. Allowed options are [%s].', implode(', ', $optionsExtraKeys), implode(', ', array_keys(static::DEFAULT_OPTIONS))));
        }

        // check for extra keys in options
        $queryExtraKeys = array_diff(array_keys($query), array_keys(static::DEFAULT_OPTIONS));
        if (0 < \count($queryExtraKeys)) {
            throw new InvalidArgumentException(\sprintf('Unknown option found in DSN: [%s]. Allowed options are [%s].', implode(', ', $queryExtraKeys), implode(', ', array_keys(static::DEFAULT_OPTIONS))));
        }

        return $configuration;
    }

    /**
     * @param int $delay The delay in milliseconds
     *
     * @return string The inserted id
     *
     * @throws DBALException
     */
    public function send(string $body, array $headers, int $delay = 0): string
    {
        $parameters = $this->getInsertParameters(\DateTimeImmutable::createFromTimestamp(microtime(true)), $body, $headers, $delay);

        return $this->executeInsert(fn () => $this->insert($this->getInsertSql(1), $parameters, self::INSERT_TYPES));
    }

    /**
     * Inserts messages in one transaction, with as few statements as the platform allows.
     *
     * @param non-empty-array<array{string, array, int}> $messages The arguments of send() for each message
     *
     * @return array<string> The inserted ids by the key of the messages, when the platform tells them
     *
     * @throws DBALException
     */
    public function sendBatch(array $messages): array
    {
        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));
        $platform = $this->driverConnection->getDatabasePlatform();

        if (!$platform instanceof AbstractMySQLPlatform && !$platform instanceof PostgreSQLPlatform && !$platform instanceof SQLitePlatform && !$platform instanceof SQLServerPlatform) {
            $sql = $this->getInsertSql(1);

            return $this->executeInsert(fn () => \array_map(fn (array $message) => $this->insert($sql, $this->getInsertParameters($now, ...$message), self::INSERT_TYPES), $messages));
        }

        $maxRows = $platform instanceof PostgreSQLPlatform ? self::POSTGRESQL_MAX_BATCH_ROWS : self::MAX_BATCH_ROWS;
        $batches = [];
        $batch = [];
        $batchSize = 0;

        foreach ($messages as $key => $message) {
            $parameters = $this->getInsertParameters($now, ...$message);
            $size = \strlen($parameters[0]) + \strlen($parameters[1]);

            if ($batch && ($maxRows === \count($batch) || self::MAX_BATCH_SIZE < $batchSize + $size)) {
                $batches[] = $batch;
                $batch = [];
                $batchSize = 0;
            }

            $batch[$key] = $parameters;
            $batchSize += $size;
        }

        $batches[] = $batch;

        return $this->executeInsert(function () use ($batches, $platform) {
            $ids = [];

            foreach ($batches as $batch) {
                $sql = $this->getInsertSql(\count($batch));
                $parameters = array_merge(...array_values($batch));
                $types = array_merge(...array_fill(0, \count($batch), self::INSERT_TYPES));

                if ($platform instanceof PostgreSQLPlatform) {
                    $ids += array_combine(array_keys($batch), \array_map(\strval(...), $this->driverConnection->fetchFirstColumn($sql.' RETURNING id', $parameters, $types)));
                } else {
                    $this->driverConnection->executeStatement($sql, $parameters, $types);
                }
            }

            return $ids;
        });
    }

    public function get(int $fetchSize = 1): ?array
    {
        if (!$this->driverConnection->isTransactionActive() && $this->driverConnection->getDatabasePlatform() instanceof SQLitePlatform) {
            return $this->getFromSqlite($fetchSize);
        }

        if ($this->driverConnection->getDatabasePlatform() instanceof PostgreSQLPlatform && !$this->driverConnection->isTransactionActive()) {
            return $this->getFromPostgreSql($fetchSize);
        }

        get:
        $this->driverConnection->beginTransaction();
        try {
            $query = $this->createAvailableMessagesQueryBuilder()
                ->orderBy('available_at', 'ASC')
                ->setMaxResults($fetchSize);

            if ($this->driverConnection->getDatabasePlatform() instanceof OraclePlatform) {
                $query->select('m.id');
            }

            // Append pessimistic write lock to FROM clause if db platform supports it
            $sql = $query->getSQL();

            // Wrap the rownum query in a sub-query to allow writelocks without ORA-02014 error
            if ($this->driverConnection->getDatabasePlatform() instanceof OraclePlatform) {
                $query = $this->createQueryBuilder('w')
                    ->where('w.id IN ('.str_replace('SELECT a.* FROM', 'SELECT a.id FROM', $sql).')')
                    ->setParameters($query->getParameters(), $query->getParameterTypes());

                $sql = $query->getSQL();
            }

            $sql = $this->addLockMode($query, $sql);

            $doctrineEnvelopes = $this->executeQuery(
                $sql,
                $query->getParameters(),
                $query->getParameterTypes()
            )->fetchAllAssociative();

            if ([] === $doctrineEnvelopes) {
                $this->driverConnection->commit();
                $this->queueEmptiedAt = microtime(true) * 1000;

                return null;
            }
            // Postgres can "group" notifications having the same channel and payload
            // We need to be sure to empty the queue before blocking again
            $this->queueEmptiedAt = null;

            $doctrineEnvelopes = \array_map($this->decodeEnvelopeHeaders(...), $doctrineEnvelopes);

            $now = \DateTimeImmutable::createFromTimestamp(microtime(true));

            if (1 === \count($doctrineEnvelopes)) {
                $queryBuilder = $this->driverConnection->createQueryBuilder()
                    ->update($this->configuration['table_name'])
                    ->set('delivered_at', '?')
                    ->where('id = ?');

                $this->executeStatement($queryBuilder->getSQL(), [
                    $now,
                    $doctrineEnvelopes[0]['id'],
                ], [
                    Types::DATETIME_IMMUTABLE,
                ]);
            } else {
                $ids = array_column($doctrineEnvelopes, 'id');
                $queryBuilder = $this->driverConnection->createQueryBuilder()
                    ->update($this->configuration['table_name'])
                    ->set('delivered_at', '?')
                    ->where('id IN (?)');

                $this->executeStatement($queryBuilder->getSQL(), [
                    $now,
                    $ids,
                ], [
                    Types::DATETIME_IMMUTABLE,
                    ArrayParameterType::STRING,
                ]);
            }

            $this->driverConnection->commit();

            foreach ($doctrineEnvelopes as $doctrineEnvelope) {
                $this->deliveredAt[$doctrineEnvelope['id']] = $now;
            }

            return $doctrineEnvelopes;
        } catch (\Throwable $e) {
            if ($this->driverConnection->isTransactionActive()) {
                $this->driverConnection->rollBack();
            }

            if ($this->autoSetup && $e instanceof TableNotFoundException) {
                $this->setupMissingTable();
                goto get;
            }

            throw $e;
        }
    }

    public function ack(string $id): bool
    {
        unset($this->deliveredAt[$id]);

        try {
            return $this->driverConnection->delete($this->configuration['table_name'], ['id' => $id]) > 0;
        } catch (DBALException $exception) {
            throw new TransportException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param list<string> $ids
     */
    public function ackBatch(array $ids): void
    {
        foreach (array_chunk($ids, self::MAX_BATCH_ROWS) as $chunk) {
            $queryBuilder = $this->driverConnection->createQueryBuilder()
                ->delete($this->configuration['table_name'])
                ->where('id IN (?)');

            try {
                $this->driverConnection->executeStatement($queryBuilder->getSQL(), [$chunk], [ArrayParameterType::STRING]);
            } catch (DBALException $exception) {
                throw new TransportException($exception->getMessage(), 0, $exception);
            }

            foreach ($chunk as $id) {
                unset($this->deliveredAt[$id]);
            }
        }
    }

    public function reject(string $id): bool
    {
        unset($this->deliveredAt[$id]);

        try {
            return $this->driverConnection->delete($this->configuration['table_name'], ['id' => $id]) > 0;
        } catch (DBALException $exception) {
            throw new TransportException($exception->getMessage(), 0, $exception);
        }
    }

    public function keepalive(string $id, ?int $seconds = null): void
    {
        $this->checkKeepaliveInterval($seconds);

        // No transaction here: the keepalive runs from a SIGALRM handler that can interrupt the
        // connection between the driver call and the nesting-level update, where beginTransaction()
        // would issue a SAVEPOINT against an idle session and corrupt the nesting state.
        $deliveredAt = $this->deliveredAt[$id] ?? null;
        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));

        try {
            $queryBuilder = $this->driverConnection->createQueryBuilder()
                ->update($this->configuration['table_name'])
                ->set('delivered_at', '?')
                ->where('id = ?');
            $parameters = [$now, $id];
            $types = [Types::DATETIME_IMMUTABLE];

            if (null !== $deliveredAt) {
                // a late keepalive must not renew a message that was delivered again since, e.g. to another worker after the redeliver timeout
                $queryBuilder->andWhere('delivered_at = ?');
                $parameters[] = $deliveredAt;
                $types[2] = Types::DATETIME_IMMUTABLE;
            }

            $updated = $this->executeStatement($queryBuilder->getSQL(), $parameters, $types);
        } catch (\Throwable $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (null !== $deliveredAt && 0 < $updated) {
            $this->deliveredAt[$id] = $now;
        }
    }

    /**
     * @param list<string> $ids
     */
    public function keepaliveBatch(array $ids, ?int $seconds = null): void
    {
        $this->checkKeepaliveInterval($seconds);

        try {
            $postgres = $this->driverConnection->getDatabasePlatform() instanceof PostgreSQLPlatform;
            if ($postgres && $this->driverConnection instanceof PrimaryReadReplicaConnection) {
                $this->driverConnection->ensureConnectedToPrimary();
            }
        } catch (\Throwable $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        // A failed request should not prevent the worker from renewing the remaining deliveries.
        $failure = null;
        foreach ($postgres ? array_chunk($ids, self::MAX_BATCH_ROWS) : [$ids] as $batch) {
            if ($postgres) {
                try {
                    $this->keepalivePostgreSqlBatch($batch);
                    continue;
                } catch (\Throwable $e) {
                    $failure ??= $e;
                    // A failed UPDATE rolls back the whole batch. Give the other deliveries a chance to renew.
                    if (1 === \count($batch) || !$e instanceof DBALException || $this->driverConnection->isTransactionActive()) {
                        continue;
                    }
                }
            }

            foreach ($batch as $id) {
                try {
                    $this->keepalive($id, $seconds);
                } catch (\Throwable $e) {
                    $failure ??= $e;
                }
            }
        }

        if ($failure) {
            throw $failure instanceof TransportException ? $failure : new TransportException($failure->getMessage(), 0, $failure);
        }
    }

    /**
     * Makes a message that get() returned available again, unless it was delivered again since, e.g. to another worker after the redeliver timeout.
     */
    public function release(string $id): void
    {
        if (null === $deliveredAt = $this->deliveredAt[$id] ?? null) {
            return;
        }

        unset($this->deliveredAt[$id]);

        try {
            $queryBuilder = $this->driverConnection->createQueryBuilder()
                ->update($this->configuration['table_name'])
                ->set('delivered_at', 'NULL')
                ->where('id = ?')
                ->andWhere('delivered_at = ?');

            $released = $this->driverConnection->executeStatement($queryBuilder->getSQL(), [$id, $deliveredAt], [1 => Types::DATETIME_IMMUTABLE]);

            if ($released && $this->driverConnection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                // wake up the workers that wait for a message, as sending one does
                $this->driverConnection->executeStatement('SELECT pg_notify(?, ?)', [$this->configuration['table_name'], $this->configuration['queue_name']]);
            }
        } catch (DBALException $exception) {
            throw new TransportException($exception->getMessage(), 0, $exception);
        }
    }

    public function setup(): void
    {
        $configuration = $this->driverConnection->getConfiguration();
        $assetFilter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(function ($tableName) {
            if ($tableName instanceof NamedObject) {
                // DBAL 4.4+
                $tableName = $tableName->getObjectName()->toString();
            } elseif ($tableName instanceof AbstractAsset) {
                // DBAL < 4.4
                $tableName = $tableName->getName();
            }

            if (!\is_string($tableName)) {
                throw new \TypeError(\sprintf('The table name must be an instance of "%s" or a string ("%s" given).', AbstractAsset::class, get_debug_type($tableName)));
            }

            // SchemaAssetsFilter needs to match the messenger table name and also the messenger sequence name to make $schemaDiff work correctly in updateSchema()
            // This may also work for other databases if their sequence name is suffixed with '_seq', '_id_seq' or similar.
            return str_starts_with($tableName, $this->configuration['table_name']); // MESSENGER_MESSAGES*
        });

        try {
            $this->updateSchema();
        } finally {
            $configuration->setSchemaAssetsFilter($assetFilter);
        }

        $this->autoSetup = false;
    }

    /**
     * @return array{count: int, delayed: int, oldest_ready_age: int|null, in_flight: int}
     */
    public function getQueueStats(): array
    {
        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));
        $redeliverLimit = $now->modify(\sprintf('-%d seconds', $this->configuration['redeliver_timeout']));
        $query = $this->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->addSelect('COUNT(CASE WHEN m.delivered_at >= ? THEN 1 END)')
            ->addSelect('COUNT(CASE WHEN (m.delivered_at IS NULL OR m.delivered_at < ?) AND m.available_at <= ? THEN 1 END)')
            ->addSelect('MIN(CASE WHEN m.delivered_at IS NULL OR m.delivered_at < ? THEN m.available_at END)')
            ->where('m.queue_name = ?')
        ;

        [$total, $inFlight, $ready, $oldest] = $this->executeQuery($query->getSQL(), [
            $redeliverLimit,
            $redeliverLimit,
            $now,
            $redeliverLimit,
            $this->configuration['queue_name'],
        ], [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, Types::STRING])->fetchNumeric();

        return [
            'count' => (int) $ready,
            'delayed' => $total - $ready - $inFlight,
            'oldest_ready_age' => $ready ? $now->getTimestamp() - (new \DateTimeImmutable($oldest, $now->getTimezone()))->getTimestamp() : null,
            'in_flight' => (int) $inFlight,
        ];
    }

    public function getMessageCount(): int
    {
        $queryBuilder = $this->createAvailableMessagesQueryBuilder()
            ->select('COUNT(m.id) AS message_count')
            ->setMaxResults(1);

        return $this->executeQuery($queryBuilder->getSQL(), $queryBuilder->getParameters(), $queryBuilder->getParameterTypes())->fetchOne();
    }

    public function findAll(?int $limit = null): array
    {
        $queryBuilder = $this->createAvailableMessagesQueryBuilder();

        if (null !== $limit) {
            $queryBuilder->setMaxResults($limit);
        }

        return \array_map(
            $this->decodeEnvelopeHeaders(...),
            $this->executeQuery($queryBuilder->getSQL(), $queryBuilder->getParameters(), $queryBuilder->getParameterTypes())->fetchAllAssociative()
        );
    }

    /**
     * Reads the available messages in batches, so that they are not all loaded in memory at once.
     *
     * The messages that were never delivered come first, then the ones whose delivery timed out.
     *
     * @return \Generator<int, array>
     */
    public function findAllInBatches(): \Generator
    {
        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));

        if (null === $maxId = $this->executeQuery($this->createQueryBuilder()->select('MAX(m.id)')->getSQL())->fetchOne()) {
            return;
        }

        foreach ([false, true] as $deliveryTimedOut) {
            $queryBuilder = $this->createQueryBuilder()
                ->where('m.queue_name = ?')
                ->andWhere('m.available_at <= ?')
                ->andWhere('m.id <= ?');
            $parameters = [$this->configuration['queue_name'], $now, $maxId];
            $types = [Types::STRING, Types::DATETIME_IMMUTABLE, Types::BIGINT];

            // the next batches are read in the order of the index, so the database does not sort the messages that have the same "available_at"
            if ($deliveryTimedOut) {
                $queryBuilder->andWhere('m.delivered_at < ?');
                $parameters[] = $now->modify(\sprintf('-%d seconds', $this->configuration['redeliver_timeout']));
                $types[] = Types::DATETIME_IMMUTABLE;
                $orderBy = 'm.delivered_at, m.id';
                $nextQueryBuilders = [
                    [(clone $queryBuilder)->andWhere('m.available_at = ?')->andWhere('m.delivered_at = ?')->andWhere('m.id > ?')->orderBy('m.id'), ['available_at', 'delivered_at', 'id']],
                    [(clone $queryBuilder)->andWhere('m.available_at = ?')->andWhere('m.delivered_at > ?')->orderBy($orderBy), ['available_at', 'delivered_at']],
                ];
            } else {
                // MySQL sorts the messages when "delivered_at" is in the ORDER BY, PostgreSQL and Oracle when it is not
                $orderBy = $this->driverConnection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'm.id' : 'm.delivered_at, m.id';
                $nextQueryBuilders = [
                    [(clone $queryBuilder)->andWhere('m.delivered_at IS NULL')->andWhere('m.available_at = ?')->andWhere('m.id > ?')->orderBy($orderBy), ['available_at', 'id']],
                ];
                // SQLite sorts the messages that have the same "available_at" unless "delivered_at" is in the ORDER BY and its condition is not written "IS NULL"
                $queryBuilder->andWhere('NOT (m.delivered_at IS NOT NULL)');
            }

            $queryBuilder->orderBy('m.available_at, '.$orderBy)->setMaxResults(self::LISTING_BATCH_SIZE);
            $doctrineEnvelopes = $this->executeQuery($queryBuilder->getSQL(), $parameters, $types)->fetchAllAssociative();
            $nextQueryBuilders[] = [$queryBuilder->andWhere('m.available_at > ?'), ['available_at']];

            while (true) {
                foreach ($doctrineEnvelopes as $doctrineEnvelope) {
                    yield $this->decodeEnvelopeHeaders($doctrineEnvelope);
                }

                if (self::LISTING_BATCH_SIZE > \count($doctrineEnvelopes)) {
                    break;
                }

                $last = end($doctrineEnvelopes);
                $doctrineEnvelopes = [];

                foreach ($nextQueryBuilders as [$nextQueryBuilder, $columns]) {
                    $nextQueryBuilder->setMaxResults(self::LISTING_BATCH_SIZE - \count($doctrineEnvelopes));
                    array_push($doctrineEnvelopes, ...$this->executeQuery($nextQueryBuilder->getSQL(), [...$parameters, ...\array_map(static fn (string $column) => $last[$column], $columns)], $types)->fetchAllAssociative());

                    if (self::LISTING_BATCH_SIZE === \count($doctrineEnvelopes)) {
                        break;
                    }
                }
            }
        }
    }

    public function find(mixed $id): ?array
    {
        // Some platforms cast malformed IDs to existing integer IDs, others fail on IDs that don't fit in a BIGINT.
        if (\is_string($id) && preg_match('/^(-?)0*([0-9]{1,19})$/D', $id, $m)) {
            if (19 === \strlen($m[2]) && 0 < strcmp($m[2], $m[1] ? '9223372036854775808' : '9223372036854775807')) {
                return null;
            }
        } elseif (!\is_int($id)) {
            return null;
        }

        $queryBuilder = $this->createQueryBuilder()
            ->where('m.id = ? and m.queue_name = ?');

        $data = $this->executeQuery($queryBuilder->getSQL(), [$id, $this->configuration['queue_name']])->fetchAssociative();

        return false === $data ? null : $this->decodeEnvelopeHeaders($data);
    }

    /**
     * @internal
     *
     * @param-immediately-invoked-callable $isSameDatabase
     */
    public function configureSchema(Schema $schema, DBALConnection $forConnection, \Closure $isSameDatabase): Schema
    {
        if ($schema->hasTable($this->configuration['table_name'])) {
            return $schema;
        }

        if ($forConnection !== $this->driverConnection && !$isSameDatabase($this->executeStatement(...))) {
            return $schema;
        }

        return $this->addTableToSchema($schema);
    }

    /**
     * SQLite has no row locks, and a transaction that has read fails instead of waiting when another one is writing.
     * So read without a transaction, then take the messages only if no other worker did in the meantime.
     */
    private function getFromSqlite(int $fetchSize): ?array
    {
        $updateSql = $this->driverConnection->createQueryBuilder()
            ->update($this->configuration['table_name'])
            ->set('delivered_at', '?')
            ->where('id = ?')
            ->andWhere('delivered_at is null OR delivered_at < ?')
            ->getSQL();

        do {
            $query = $this->createAvailableMessagesQueryBuilder()
                ->orderBy('available_at', 'ASC')
                ->setMaxResults($fetchSize);

            if (!$doctrineEnvelopes = $this->executeQuery($query->getSQL(), $query->getParameters(), $query->getParameterTypes())->fetchAllAssociative()) {
                return null;
            }

            $now = \DateTimeImmutable::createFromTimestamp(microtime(true));
            $redeliverLimit = $now->modify(\sprintf('-%d seconds', $this->configuration['redeliver_timeout']));
            $taken = $this->driverConnection->transactional(fn () => array_filter($doctrineEnvelopes, fn (array $doctrineEnvelope) => $this->executeStatement($updateSql, [
                $now,
                $doctrineEnvelope['id'],
                $redeliverLimit,
            ], [
                Types::DATETIME_IMMUTABLE,
                Types::STRING,
                Types::DATETIME_IMMUTABLE,
            ])));
        } while (!$taken);

        foreach ($taken as $doctrineEnvelope) {
            $this->deliveredAt[$doctrineEnvelope['id']] = $now;
        }

        return \array_map($this->decodeEnvelopeHeaders(...), array_values($taken));
    }

    private function getFromPostgreSql(int $fetchSize): ?array
    {
        if ($this->driverConnection instanceof PrimaryReadReplicaConnection) {
            $this->driverConnection->ensureConnectedToPrimary();
        }

        $query = $this->createAvailableMessagesQueryBuilder()
            ->orderBy('available_at', 'ASC')
            ->setMaxResults($fetchSize)
            ->forUpdate(ConflictResolutionMode::SKIP_LOCKED);
        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));

        // Pass the locked ids as an array so the update can use the primary key even for a long queue.
        // RETURNING does not guarantee order. Read the original rows to preserve their previous delivery times.
        $sql = \sprintf(<<<'SQL'
            WITH batch AS (%s), claimed AS (
                UPDATE %s SET delivered_at = ?
                WHERE id = ANY(ARRAY(SELECT id FROM batch))
                RETURNING id
            )
            SELECT batch.* FROM batch JOIN claimed USING (id) ORDER BY available_at, id
            SQL, $query->getSQL(), $this->configuration['table_name']);

        $messages = $this->executeQuery($sql, [...$query->getParameters(), $now], [...$query->getParameterTypes(), Types::DATETIME_IMMUTABLE])->fetchAllAssociative();
        if (!$messages) {
            $this->queueEmptiedAt = microtime(true) * 1000;

            return null;
        }
        // Postgres can "group" notifications having the same channel and payload
        // We need to be sure to empty the queue before blocking again
        $this->queueEmptiedAt = null;

        foreach ($messages as $message) {
            $this->deliveredAt[$message['id']] = $now;
        }

        return \array_map($this->decodeEnvelopeHeaders(...), $messages);
    }

    private function createAvailableMessagesQueryBuilder(): QueryBuilder
    {
        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));
        $redeliverLimit = $now->modify(\sprintf('-%d seconds', $this->configuration['redeliver_timeout']));

        return $this->createQueryBuilder()
            ->where('m.queue_name = ?')
            ->andWhere('m.delivered_at is null OR m.delivered_at < ?')
            ->andWhere('m.available_at <= ?')
            ->setParameters([
                $this->configuration['queue_name'],
                $redeliverLimit,
                $now,
            ], [
                Types::STRING,
                Types::DATETIME_IMMUTABLE,
                Types::DATETIME_IMMUTABLE,
            ]);
    }

    private function createQueryBuilder(string $alias = 'm'): QueryBuilder
    {
        $queryBuilder = $this->driverConnection->createQueryBuilder()
            ->from($this->configuration['table_name'], $alias);

        $alias .= '.';

        if (!$this->driverConnection->getDatabasePlatform() instanceof FirebirdPlatform
            && !$this->driverConnection->getDatabasePlatform() instanceof OraclePlatform
        ) {
            return $queryBuilder->select($alias.'*');
        }

        // Oracle databases use UPPER CASE on tables and column identifiers.
        // Column alias is added to force the result to be lowercase even when the actual field is all caps.

        return $queryBuilder->select(str_replace(', ', ', '.$alias,
            $alias.'id AS "id", body AS "body", headers AS "headers", queue_name AS "queue_name", '.
            'created_at AS "created_at", available_at AS "available_at", '.
            'delivered_at AS "delivered_at"'
        ));
    }

    private function setupMissingTable(): void
    {
        try {
            $this->setup();
        } catch (DBALException $e) {
            try {
                $this->driverConnection->executeQuery('SELECT 1 FROM '.$this->configuration['table_name'].' WHERE 1 = 0')->free();
            } catch (DBALException) {
                throw $e;
            }

            $this->autoSetup = false;
        }
    }

    private function executeQuery(string $sql, array $parameters = [], array $types = []): Result
    {
        try {
            return $this->driverConnection->executeQuery($sql, $parameters, $types);
        } catch (TableNotFoundException $e) {
            if (!$this->autoSetup || $this->driverConnection->isTransactionActive()) {
                throw $e;
            }
        }

        $this->setupMissingTable();

        return $this->driverConnection->executeQuery($sql, $parameters, $types);
    }

    private function checkKeepaliveInterval(?int $seconds): void
    {
        if (null !== $seconds && $this->configuration['redeliver_timeout'] < $seconds) {
            throw new TransportException(\sprintf('Doctrine redeliver_timeout (%ds) cannot be smaller than the keepalive interval (%ds).', $this->configuration['redeliver_timeout'], $seconds));
        }
    }

    /**
     * @param non-empty-list<string> $ids
     */
    private function keepalivePostgreSqlBatch(array $ids): void
    {
        // Messages fetched or renewed together share the same delivered_at.
        $groups = [];
        foreach ($ids as $id) {
            $groups[isset($this->deliveredAt[$id]) ? spl_object_id($this->deliveredAt[$id]) : 0][] = $id;
        }

        $now = \DateTimeImmutable::createFromTimestamp(microtime(true));
        $parameters = [$now];
        $types = [Types::DATETIME_IMMUTABLE];
        $conditions = [];
        foreach ($groups as $group) {
            $parameters[] = $group;
            $types[] = ArrayParameterType::STRING;
            if (isset($this->deliveredAt[$group[0]])) {
                $conditions[] = '(id IN (?) AND delivered_at = ?)';
                $parameters[] = $this->deliveredAt[$group[0]];
                $types[] = Types::DATETIME_IMMUTABLE;
            } else {
                $conditions[] = 'id IN (?)';
            }
        }

        // A late keepalive can match only part of the batch. Remember the new timestamp only for the rows we renewed.
        $sql = 'UPDATE '.$this->configuration['table_name'].' SET delivered_at = ? WHERE '.implode(' OR ', $conditions).' RETURNING id';
        foreach ($this->executeQuery($sql, $parameters, $types)->fetchFirstColumn() as $id) {
            if (isset($this->deliveredAt[$id])) {
                $this->deliveredAt[$id] = $now;
            }
        }
    }

    protected function executeStatement(string $sql, array $parameters = [], array $types = []): int|string
    {
        try {
            return $this->driverConnection->executeStatement($sql, $parameters, $types);
        } catch (TableNotFoundException $e) {
            if (!$this->autoSetup || $this->driverConnection->isTransactionActive()) {
                throw $e;
            }
        }

        $this->setupMissingTable();

        return $this->driverConnection->executeStatement($sql, $parameters, $types);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $insert
     *
     * @return T
     */
    private function executeInsert(\Closure $insert): mixed
    {
        insert:
        $this->driverConnection->beginTransaction();

        try {
            $result = $insert();

            if ($this->driverConnection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $this->driverConnection->executeStatement('SELECT pg_notify(?, ?)', [$this->configuration['table_name'], $this->configuration['queue_name']]);
            }

            $this->driverConnection->commit();
        } catch (\Throwable $e) {
            if ($this->driverConnection->isTransactionActive()) {
                $this->driverConnection->rollBack();
            }

            // handle setup after transaction is no longer open
            if ($this->autoSetup && $e instanceof TableNotFoundException) {
                $this->setupMissingTable();
                goto insert;
            }

            throw $e;
        }

        return $result;
    }

    private function insert(string $sql, array $parameters, array $types): string
    {
        if ($this->driverConnection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // Use PostgreSQL RETURNING clause instead of lastInsertId() to get the
            // inserted id in one operation instead of two.
            if (!$id = $this->driverConnection->fetchFirstColumn($sql.' RETURNING id', $parameters, $types)[0] ?? null) {
                throw new TransportException('no id was returned by PostgreSQL from RETURNING clause.');
            }
        } elseif ($this->driverConnection->getDatabasePlatform() instanceof OraclePlatform) {
            $sequenceName = $this->configuration['table_name'].self::ORACLE_SEQUENCES_SUFFIX;

            $this->driverConnection->executeStatement($sql, $parameters, $types);

            if (!$id = (int) $this->driverConnection->fetchOne('SELECT '.$sequenceName.'.CURRVAL FROM DUAL')) {
                throw new TransportException('no id was returned by Oracle from sequence: '.$sequenceName);
            }
        } else {
            $this->driverConnection->executeStatement($sql, $parameters, $types);

            if (!$id = $this->driverConnection->lastInsertId()) {
                throw new TransportException('lastInsertId() returned false, no id was returned.');
            }
        }

        return $id;
    }

    private function getInsertSql(int $rows): string
    {
        $sql = $this->driverConnection->createQueryBuilder()
            ->insert($this->configuration['table_name'])
            ->values([
                'body' => '?',
                'headers' => '?',
                'queue_name' => '?',
                'created_at' => '?',
                'available_at' => '?',
            ])
            ->getSQL();

        return $sql.str_repeat(', (?, ?, ?, ?, ?)', $rows - 1);
    }

    private function getInsertParameters(\DateTimeImmutable $now, string $body, array $headers, int $delay = 0): array
    {
        $availableAt = $now->modify(\sprintf('%+d milliseconds', $delay));

        if (0 < $delay && 0 !== $availableAt->getMicrosecond()) {
            // "available_at" is stored with second precision, so a truncated instant would make
            // the message available before the delay elapsed
            $availableAt = $availableAt->modify('+1 second');
        }

        try {
            $encodedHeaders = json_encode($headers, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        return [$body, $encodedHeaders, $this->configuration['queue_name'], $now, $availableAt];
    }

    private function getSchema(): Schema
    {
        return $this->addTableToSchema(new Schema([], [], $this->driverConnection->createSchemaManager()->createSchemaConfig()));
    }

    private function addTableToSchema(Schema $schema): Schema
    {
        $oracleSequenceName = null;
        $idOptions = ['autoincrement' => true, 'notnull' => true];

        // We need to create a sequence for Oracle and set the id column to get the correct nextval
        if ($this->driverConnection->getDatabasePlatform() instanceof OraclePlatform) {
            $serverVersion = $this->driverConnection->executeQuery("SELECT version FROM product_component_version WHERE product LIKE 'Oracle Database%'")->fetchOne();
            if (version_compare($serverVersion, '12.1.0', '>=')) {
                $oracleSequenceName = $this->configuration['table_name'].self::ORACLE_SEQUENCES_SUFFIX;
                // disable the creation of SEQUENCE and TRIGGER, use the sequence's nextval as default instead
                $idOptions = ['autoincrement' => false, 'notnull' => true, 'default' => $oracleSequenceName.'.nextval'];
            }
        }

        if (method_exists($schema, 'edit')) {
            $editor = $schema->edit()->addTable($this->buildSchemaTable($oracleSequenceName));
            if (null !== $oracleSequenceName) {
                $editor->addSequence(new Sequence($oracleSequenceName));
            }

            return $editor->create();
        }

        $this->configureSchemaTable($schema->createTable($this->configuration['table_name']), $idOptions);

        if (null !== $oracleSequenceName) {
            $schema->createSequence($oracleSequenceName);
        }

        return $schema;
    }

    private function buildSchemaTable(?string $oracleSequenceName): Table
    {
        $idEditor = Column::editor()->setUnquotedName('id')->setTypeName(Types::BIGINT)->setNotNull(true);

        if (null !== $oracleSequenceName) {
            // disable the creation of SEQUENCE and TRIGGER, use the sequence's nextval as default instead
            $idEditor->setAutoincrement(false)->setDefaultValue($oracleSequenceName.'.nextval');
        } else {
            $idEditor->setAutoincrement(true);
        }

        return Table::editor()
            ->setUnquotedName($this->configuration['table_name'])
            // add an internal option to mark that we created this & the non-namespaced table name
            ->setOptions([self::TABLE_OPTION_NAME => $this->configuration['table_name']])
            ->addColumn($idEditor->create())
            ->addColumn(Column::editor()->setUnquotedName('body')->setTypeName(Types::TEXT)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('headers')->setTypeName(Types::TEXT)->setNotNull(true)->create())
            // MySQL 5.6 only supports 191 characters on an indexed column in utf8mb4 mode
            ->addColumn(Column::editor()->setUnquotedName('queue_name')->setTypeName(Types::STRING)->setLength(190)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('available_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(true)->create())
            ->addColumn(Column::editor()->setUnquotedName('delivered_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create())
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true))
            ->addIndex(Index::editor()->setUnquotedColumnNames('queue_name', 'available_at', 'delivered_at', 'id'))
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     *
     * @param array<string, mixed> $idOptions
     */
    private function configureSchemaTable(Table $table, array $idOptions): void
    {
        // add an internal option to mark that we created this & the non-namespaced table name
        $table->addOption(self::TABLE_OPTION_NAME, $this->configuration['table_name']);
        $table->addColumn('id', Types::BIGINT, $idOptions);
        $table->addColumn('body', Types::TEXT, ['notnull' => true]);
        $table->addColumn('headers', Types::TEXT, ['notnull' => true]);
        // MySQL 5.6 only supports 191 characters on an indexed column in utf8mb4 mode
        $table->addColumn('queue_name', Types::STRING, ['length' => 190, 'notnull' => true]);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
        $table->addColumn('available_at', Types::DATETIME_IMMUTABLE, ['notnull' => true]);
        $table->addColumn('delivered_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('id'))], true));
        $table->addIndex(['queue_name', 'available_at', 'delivered_at', 'id']);
    }

    private function decodeEnvelopeHeaders(array $doctrineEnvelope): array
    {
        $doctrineEnvelope['headers'] = json_decode($doctrineEnvelope['headers'], true);

        return $doctrineEnvelope;
    }

    private function updateSchema(): void
    {
        $schemaManager = $this->driverConnection->createSchemaManager();

        if (class_exists(ComparatorConfig::class)) {
            $comparator = $schemaManager->createComparator((new ComparatorConfig())->withReportModifiedIndexes(false));
        } else {
            $comparator = $schemaManager->createComparator();
        }

        $schemaDiff = $comparator->compareSchemas($schemaManager->introspectSchema(), $this->getSchema());
        $platform = $this->driverConnection->getDatabasePlatform();

        if ($platform->supportsSchemas()) {
            foreach ($schemaDiff->getCreatedSchemas() as $schema) {
                $this->driverConnection->executeStatement($platform->getCreateSchemaSQL($schema));
            }
        }

        if ($platform->supportsSequences()) {
            foreach ($schemaDiff->getAlteredSequences() as $sequence) {
                $this->driverConnection->executeStatement($platform->getAlterSequenceSQL($sequence));
            }

            foreach ($schemaDiff->getCreatedSequences() as $sequence) {
                $this->driverConnection->executeStatement($platform->getCreateSequenceSQL($sequence));
            }
        }

        foreach ($platform->getCreateTablesSQL($schemaDiff->getCreatedTables()) as $sql) {
            $this->driverConnection->executeStatement($sql);
        }

        foreach ($schemaDiff->getAlteredTables() as $tableDiff) {
            foreach ($platform->getAlterTableSQL($tableDiff) as $sql) {
                $this->driverConnection->executeStatement($sql);
            }
        }
    }

    private function addLockMode(QueryBuilder $query, string $sql): string
    {
        $query->forUpdate(ConflictResolutionMode::SKIP_LOCKED);
        try {
            return $query->getSQL();
        } catch (DBALException) {
            return $this->fallBackToForUpdate($query, $sql);
        }
    }

    private function fallBackToForUpdate(QueryBuilder $query, string $sql): string
    {
        $query->forUpdate();
        try {
            return $query->getSQL();
        } catch (DBALException) {
            return $sql;
        }
    }
}
