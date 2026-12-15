<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Adapter;

use PHPUnit\Framework\Attributes\Group;
use Predis\Connection\StreamConnection;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

#[Group('integration')]
class PredisAdapterTest extends AbstractRedisAdapterTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$redis = new \Predis\Client(array_combine(['host', 'port'], explode(':', getenv('REDIS_HOST')) + [1 => 6379]), ['prefix' => 'prefix_']);
    }

    public function testCreateConnection()
    {
        $redisHost = getenv('REDIS_HOST');

        $redis = RedisAdapter::createConnection('redis://'.$redisHost.'/1', ['class' => \Predis\Client::class, 'timeout' => 3]);
        $this->assertInstanceOf(\Predis\Client::class, $redis);

        $connection = $redis->getConnection();
        $this->assertInstanceOf(StreamConnection::class, $connection);

        $redisHost = explode(':', $redisHost);
        $connectionParameters = $connection->getParameters()->toArray();

        $params = [
            'scheme' => 'tcp',
            'host' => $redisHost[0],
            'port' => (int) ($redisHost[1] ?? 6379),
            'persistent' => false,
            'timeout' => 3,
            'read_write_timeout' => 0,
            'tcp_nodelay' => true,
            'database' => '1',
        ];

        if (isset($connectionParameters['conn_uid'])) {
            $params['conn_uid'] = $connectionParameters['conn_uid']; // if present, the value cannot be predicted
        }

        $this->assertSame($params, $connectionParameters);
    }

    public function testCreateConnectionWithAuthFromQueryString()
    {
        $redisHost = getenv('REDIS_HOST');

        $redis = RedisAdapter::createConnection('redis://'.$redisHost.'/1?auth=p4ssw0rd', ['class' => \Predis\Client::class]);

        $this->assertSame('p4ssw0rd', $redis->getConnection()->getParameters()->toArray()['password'] ?? null);
    }

    public function testCreateConnectionWithAclAuthFromOptions()
    {
        $redisHost = getenv('REDIS_HOST');

        $redis = RedisAdapter::createConnection('redis://'.$redisHost.'/1', ['class' => \Predis\Client::class, 'auth' => ['user', 'p4ssw0rd']]);

        $parameters = $redis->getConnection()->getParameters()->toArray();

        $this->assertSame('user', $parameters['username'] ?? null);
        $this->assertSame('p4ssw0rd', $parameters['password'] ?? null);
    }

    public function testCreateConnectionWithAnInvalidAuthShape()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Redis DSN: the "auth" parameter must be a string, or a list of exactly two elements for ACL, "[username, password]".');

        RedisAdapter::createConnection('redis://'.getenv('REDIS_HOST').'/1?auth[user]=u&auth[pass]=p', ['class' => \Predis\Client::class]);
    }

    public function testCreateSslConnection()
    {
        $redisHost = getenv('REDIS_HOST');

        $redis = RedisAdapter::createConnection('rediss://'.$redisHost.'/1?ssl[verify_peer]=0', ['class' => \Predis\Client::class, 'timeout' => 3]);
        $this->assertInstanceOf(\Predis\Client::class, $redis);

        $connection = $redis->getConnection();
        $this->assertInstanceOf(StreamConnection::class, $connection);

        $redisHost = explode(':', $redisHost);
        $connectionParameters = $connection->getParameters()->toArray();

        $params = [
            'scheme' => 'tls',
            'host' => $redisHost[0],
            'port' => (int) ($redisHost[1] ?? 6379),
            'ssl' => ['verify_peer' => false],
            'persistent' => false,
            'timeout' => 3,
            'read_write_timeout' => 0,
            'tcp_nodelay' => true,
            'database' => '1',
        ];

        if (isset($connectionParameters['conn_uid'])) {
            $params['conn_uid'] = $connectionParameters['conn_uid']; // if present, the value cannot be predicted
        }

        $this->assertSame($params, $connectionParameters);
    }

    public function testAclUserPasswordAuth()
    {
        // creating user via php-redis cause Predis (v1.1.10) does not support ACL command yet
        $redis = RedisAdapter::createConnection('redis://'.getenv('REDIS_HOST'));

        if (version_compare($redis->info()['redis_version'], '6.0', '<')) {
            $this->markTestSkipped('Redis server >= 6.0 required');
        }

        $this->assertTrue($redis->acl('SETUSER', 'predis', 'on'));
        $this->assertTrue($redis->acl('SETUSER', 'predis', '>password'));
        $this->assertTrue($redis->acl('SETUSER', 'predis', 'allkeys'));
        $this->assertTrue($redis->acl('SETUSER', 'predis', '+@all'));

        $predis = RedisAdapter::createConnection('redis://predis:password@'.getenv('REDIS_HOST'), ['class' => \Predis\Client::class]);
        $this->assertInstanceOf(\Predis\Client::class, $predis);
        $this->assertSame('OK', $predis->set(__FUNCTION__, 'value2')->getPayload());

        $this->assertSame(1, $redis->acl('DELUSER', 'predis'));
    }

    public function testClearWithGlobCharactersInConnectionPrefix()
    {
        $redis = new \Predis\Client(array_combine(['host', 'port'], explode(':', getenv('REDIS_HOST')) + [1 => 6379]), ['prefix' => 'prefix[ab]\\*?']);
        $cache = new RedisAdapter($redis, __FUNCTION__);

        $cache->save($cache->getItem('foo')->set('bar'));
        $cache->clear();

        $this->assertFalse($cache->hasItem('foo'));
    }

    public function testShutdownResetDisconnects()
    {
        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('bar'));
        $this->assertTrue(self::$redis->getConnection()->isConnected());

        $cache->reset();
        $this->assertTrue(self::$redis->getConnection()->isConnected());

        $cache->reset(true);
        $this->assertFalse(self::$redis->getConnection()->isConnected());

        $this->assertSame('bar', $cache->getItem('foo')->get());
    }

    public function testCreateSslSentinelConnection()
    {
        $redis = RedisAdapter::createConnection('rediss:?host[localhost:26379]&redis_sentinel=mymaster&ssl[verify_peer]=0', ['class' => \Predis\Client::class, 'timeout' => 3]);
        $this->assertInstanceOf(\Predis\Client::class, $redis);

        // Predis builds the connections to the master and the replicas returned by the sentinels with this factory
        $master = $redis->getOptions()->connections->create(['host' => 'master', 'port' => 6380]);

        $this->assertSame('tls', $master->getParameters()->scheme);
        $this->assertSame(['verify_peer' => false], $master->getParameters()->ssl);
    }

    public function testCreateSslClusterConnection()
    {
        $redis = RedisAdapter::createConnection('rediss:?host[localhost:7000]&redis_cluster=1&ssl[cafile]=ca.pem', ['class' => \Predis\Client::class, 'timeout' => 3]);
        $this->assertInstanceOf(\Predis\Client::class, $redis);

        // Predis builds the connections to the nodes it is redirected to with this factory
        $node = $redis->getOptions()->connections->create(['host' => 'node', 'port' => 7001]);

        $this->assertSame('tls', $node->getParameters()->scheme);
        $this->assertSame(['cafile' => 'ca.pem'], $node->getParameters()->ssl);
    }
}
