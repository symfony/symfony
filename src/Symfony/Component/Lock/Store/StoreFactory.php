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

use AsyncAws\DynamoDb\DynamoDbClient;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Lock\Bridge\DynamoDb\Store\DynamoDbStore;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * StoreFactory create stores and connections.
 *
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class StoreFactory
{
    /**
     * Advisory locks are held by the database session, not by a table: a reconnection, an explicit
     * close or the server's idle timeout releases every lock the application holds, and nothing
     * detects it. Prefer a connection dedicated to locking.
     *
     * With a Doctrine DBAL connection, the platform selects the advisory store, so a connection
     * configured without a "serverVersion" parameter connects to the database to resolve it.
     *
     * @param bool $advisory Whether to use advisory locks (PostgreSQL or MySQL) instead of the default
     *                       table-based store when reusing an existing \PDO or DBAL connection
     */
    public static function createStore(#[\SensitiveParameter] object|string $connection/* , bool $advisory = false */): PersistingStoreInterface
    {
        $advisory = 1 < \func_num_args() ? func_get_arg(1) : false;

        switch (true) {
            case $connection instanceof DynamoDbClient:
                self::requireBridgeClass(DynamoDbStore::class, 'symfony/amazon-dynamo-db-lock');

                return new DynamoDbStore($connection);

            case $connection instanceof \Redis:
            case $connection instanceof Relay:
            case $connection instanceof RelayCluster:
            case $connection instanceof \RedisArray:
            case $connection instanceof \RedisCluster:
            case $connection instanceof \Predis\ClientInterface:
                return new RedisStore($connection);

            case $connection instanceof \Memcached:
                return new MemcachedStore($connection);

            case $connection instanceof \MongoDB\Collection:
                return new MongoDbStore($connection);

            case $connection instanceof \PDO:
                if (!$advisory) {
                    return new PdoStore($connection);
                }

                return match ($driver = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
                    'pgsql' => new PostgreSqlStore($connection),
                    'mysql' => new MysqlStore($connection),
                    default => throw new InvalidArgumentException(\sprintf('The "%s" PDO driver does not support advisory locks.', $driver)),
                };

            case $connection instanceof Connection:
                if (!$advisory) {
                    return new DoctrineDbalStore($connection);
                }

                $platform = $connection->getDatabasePlatform();

                return match (true) {
                    $platform instanceof PostgreSQLPlatform => new DoctrineDbalPostgreSqlStore($connection),
                    $platform instanceof AbstractMySQLPlatform => new DoctrineDbalMysqlStore($connection),
                    default => throw new InvalidArgumentException(\sprintf('The "%s" platform does not support advisory locks.', $platform::class)),
                };

            case $connection instanceof \Zookeeper:
                return new ZookeeperStore($connection);

            case !\is_string($connection):
                throw new InvalidArgumentException(\sprintf('Unsupported Connection: "%s".', get_debug_type($connection)));
            case 'flock' === $connection:
                return new FlockStore();

            case str_starts_with($connection, 'flock://'):
                return new FlockStore(substr($connection, 8));

            case 'flock+remove' === $connection:
                return new FlockStore(null, true);

            case str_starts_with($connection, 'flock+remove://'):
                return new FlockStore(substr($connection, 15), true);

            case 'semaphore' === $connection:
                return new SemaphoreStore();

            case str_starts_with($connection, 'semaphore://'):
                return new SemaphoreStore(rawurldecode(substr($connection, 12)));

            case str_starts_with($connection, 'dynamodb://'):
                self::requireBridgeClass(DynamoDbStore::class, 'symfony/amazon-dynamo-db-lock');

                return new DynamoDbStore($connection);

            case str_starts_with($connection, 'redis:'):
            case str_starts_with($connection, 'rediss:'):
            case str_starts_with($connection, 'valkey:'):
            case str_starts_with($connection, 'valkeys:'):
            case str_starts_with($connection, 'memcached:'):
                if (!class_exists(AbstractAdapter::class)) {
                    throw new InvalidArgumentException('Unsupported Redis or Memcached DSN. Try running "composer require symfony/cache".');
                }
                $storeClass = str_starts_with($connection, 'memcached:') ? MemcachedStore::class : RedisStore::class;
                $connection = AbstractAdapter::createConnection($connection, ['lazy' => true]);

                return new $storeClass($connection);

            case str_starts_with($connection, 'mongodb'):
                return new MongoDbStore($connection);

            case str_starts_with($connection, 'mssql://'):
            case str_starts_with($connection, 'mysql://'):
            case str_starts_with($connection, 'mysql2://'):
            case str_starts_with($connection, 'oci8://'):
            case str_starts_with($connection, 'pdo_oci://'):
            case str_starts_with($connection, 'pgsql://'):
            case str_starts_with($connection, 'postgres://'):
            case str_starts_with($connection, 'postgresql://'):
            case str_starts_with($connection, 'sqlite://'):
            case str_starts_with($connection, 'sqlite3://'):
                return new DoctrineDbalStore($connection);

            case str_starts_with($connection, 'mysql:'):
            case str_starts_with($connection, 'oci:'):
            case str_starts_with($connection, 'pgsql:'):
            case str_starts_with($connection, 'sqlsrv:'):
            case str_starts_with($connection, 'sqlite:'):
                return new PdoStore($connection);

            case str_starts_with($connection, 'pgsql+fencing:'):
            case str_starts_with($connection, 'postgres+fencing://'):
            case str_starts_with($connection, 'postgresql+fencing://'):
                return new PostgreSqlFencingStore(preg_replace('/^([^:+]+)\+fencing/', '$1', $connection));

            case str_starts_with($connection, 'pgsql+advisory://'):
            case str_starts_with($connection, 'postgres+advisory://'):
            case str_starts_with($connection, 'postgresql+advisory://'):
                return new DoctrineDbalPostgreSqlStore($connection);

            case str_starts_with($connection, 'pgsql+advisory:'):
                return new PostgreSqlStore(preg_replace('/^([^:+]+)\+advisory/', '$1', $connection));

            case str_starts_with($connection, 'mysql+advisory://'):
            case str_starts_with($connection, 'mysql2+advisory://'):
                return new DoctrineDbalMysqlStore($connection);

            case str_starts_with($connection, 'mysql+advisory:'):
                return new MysqlStore(preg_replace('/^([^:+]+)\+advisory/', '$1', $connection));

            case str_starts_with($connection, 'zookeeper://'):
                return new ZookeeperStore(ZookeeperStore::createConnection($connection));

            case 'in-memory' === $connection:
                return new InMemoryStore();

            case 'null' === $connection:
                return new NullStore();
        }

        throw new InvalidArgumentException('No lock store supports the given DSN.');
    }

    private static function requireBridgeClass(string $class, string $package): void
    {
        if (!class_exists($class)) {
            throw new \LogicException(\sprintf('Class "%s" is missing. Try running "composer require %s" to install the lock store package.', $class, $package));
        }
    }
}
