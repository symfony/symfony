<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Redis\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;

#[RequiresPhpExtension('redis')]
class ConnectionTest extends TestCase
{
    public function testFromInvalidDsn()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The given Redis DSN is invalid.');

        Connection::fromDsn('redis://');
    }

    public function testFromDsnWithNonArrayHostQueryParameterDoesNotLeakCredentials()
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->never())->method('connect');

        try {
            Connection::fromDsn('redis://user:s3cr3t@localhost/queue?host=foo', [], $redis);
            $this->fail('An exception should have been thrown.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Invalid Redis DSN: query parameter "host" must be an array.', $e->getMessage());
            $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }

    public function testFromDsnWithInvalidQueryOptions()
    {
        $cases = [
            'redeliver_timeout=1.5' => 'Option "redeliver_timeout" of the Redis Messenger transport must be an integer.',
            'claim_interval=1m' => 'Option "claim_interval" of the Redis Messenger transport must be an integer.',
            'dbindex=' => 'Option "dbindex" of the Redis Messenger transport must be an integer.',
            'stream_max_entries=10k' => 'Option "stream_max_entries" of the Redis Messenger transport must be an integer.',
            'timeout=1s' => 'Option "timeout" of the Redis Messenger transport must be a number.',
            'delete_after_ack=ture' => 'Option "delete_after_ack" of the Redis Messenger transport must be a boolean.',
        ];

        foreach ($cases as $query => $message) {
            try {
                Connection::fromDsn('redis://localhost/queue?lazy=1&'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testFromDsnWithHostQueryParameterWithoutHostNames()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Redis DSN: query parameter "host" must list hosts as keys, like "host[hostname:port]".');

        Connection::fromDsn('redis:?host[]=redis1&sentinel=mymaster&lazy=1', [], $this->createStub(\Redis::class));
    }

    #[DataProvider('provideInvalidHostQueryParameter')]
    public function testFromDsnWithInvalidHostQueryParameter(string $host)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Invalid Redis DSN: query parameter "host[%s]" must be like "host[hostname:port]" or "host[/path/to/socket:]".', $host));

        Connection::fromDsn('redis:?host['.$host.']&sentinel=mymaster&lazy=1', [], $this->createStub(\Redis::class));
    }

    public static function provideInvalidHostQueryParameter(): iterable
    {
        yield ['redis1:'];
        yield ['redis1:0'];
        yield ['redis1:abc'];
        yield ['redis1:6379abc'];
        yield [':6379'];
    }

    public function testFromDsnWithInvalidOptions()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "redeliver_timeout" of the Redis Messenger transport must be an integer.');

        Connection::fromDsn('redis://localhost/queue', ['lazy' => true, 'redeliver_timeout' => 1.5]);
    }

    public function testFromDsn()
    {
        $this->assertEqualsConnection(
            new Connection([
                'stream' => 'queue',
                'host' => 'localhost',
                'port' => 6379,
            ], $this->createRedisMock()),
            Connection::fromDsn('redis://localhost/queue?delete_after_ack=1', [], $this->createRedisMock())
        );
    }

    public function testInvalidDsnDoesNotExposeCredentialsInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['redis://user:s3cr3t@localhost:999999/queue', 'redis://user:s3cr3t@localhost:999999/queue,redis://localhost:6379', 'redis://user:s3cr3t@/tmp/redis.sock,redis://localhost:6379', 'redis://localhost:6379?auth=s3cr3t,redis://localhost:999999'] as $dsn) {
                try {
                    Connection::fromDsn($dsn, ['lazy' => true]);
                    $this->fail('An exception should have been thrown.');
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testConnectionFailureDoesNotExposeCredentialsInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $redis = new class extends \Redis {
            public function __construct()
            {
            }

            public function connect($host, ...$args): bool
            {
                return false;
            }

            public function isConnected(): bool
            {
                return false;
            }
        };

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['redis://s3cr3t@localhost/queue', 'redis://user:s3cr3t@localhost/queue', 'redis://localhost/queue?auth=s3cr3t'] as $dsn) {
                try {
                    Connection::fromDsn($dsn, [], $redis);
                    $this->fail('An exception should have been thrown.');
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testClusterFailureDoesNotExposeCredentialsInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $redis = new class extends \RedisCluster {
            public function __construct()
            {
            }

            public function setOption($option, $value): bool
            {
                throw new \RedisException('Connection failed.');
            }
        };

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                Connection::fromDsn('redis://user:s3cr3t@localhost:6379,redis://localhost:6380', [], $redis);
                $this->fail('An exception should have been thrown.');
            } catch (\RedisException $e) {
                $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testClusterDsnWithMixedSchemesIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('All the URLs of a Redis Cluster DSN must use the same scheme.');

        Connection::fromDsn('rediss://localhost:6379,redis://localhost:6380', [], $this->createStub(\RedisCluster::class));
    }

    public function testFromDsnOnUnixSocket()
    {
        $this->assertEqualsConnection(
            new Connection([
                'stream' => 'queue',
                'host' => '/var/run/redis/redis.sock',
                'port' => 0,
            ], $this->createRedisMock()),
            Connection::fromDsn('redis:///var/run/redis/redis.sock', ['stream' => 'queue'], $this->createRedisMock())
        );
    }

    public function testFromDsnWithOptions()
    {
        $this->assertEqualsConnection(
            Connection::fromDsn('redis://localhost', ['stream' => 'queue', 'group' => 'group1', 'consumer' => 'consumer1', 'auto_setup' => false, 'stream_max_entries' => 2], $this->createRedisMock()),
            Connection::fromDsn('redis://localhost/queue/group1/consumer1?stream_max_entries=2&auto_setup=0', [], $this->createRedisMock())
        );
    }

    public function testFromDsnWithOptionsAndTrailingSlash()
    {
        $this->assertEqualsConnection(
            Connection::fromDsn('redis://localhost/', ['stream' => 'queue', 'group' => 'group1', 'consumer' => 'consumer1', 'auto_setup' => false, 'stream_max_entries' => 2], $this->createRedisMock()),
            Connection::fromDsn('redis://localhost/queue/group1/consumer1?stream_max_entries=2&auto_setup=0', [], $this->createRedisMock())
        );
    }

    #[DataProvider('provideSerializerOption')]
    public function testTheExtensionDoesNotUnserializeEntries(string $dsn, array $options)
    {
        $redis = $this->createRedisMock();
        $redis->expects($this->once())->method('setOption')->with(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_NONE);

        Connection::fromDsn($dsn, $options, $redis);
    }

    #[DataProvider('provideSerializerOption')]
    public function testTheClusterExtensionDoesNotUnserializeEntries(string $dsn, array $options)
    {
        $redis = $this->createMock(\RedisCluster::class);
        $redis->expects($this->once())->method('setOption')->with(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_NONE);

        Connection::fromDsn($dsn, $options, $redis);
    }

    public static function provideSerializerOption(): iterable
    {
        yield 'default' => ['redis://localhost/queue', []];
        yield 'none in the DSN' => ['redis://localhost/queue?serializer=0', []];
        yield 'none in the options' => ['redis://localhost/queue', ['serializer' => \Redis::SERIALIZER_NONE]];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[DataProvider('provideDeprecatedSerializerOption')]
    public function testSettingTheSerializerOfTheExtensionIsDeprecated(string $dsn, array $options, int $serializer)
    {
        $redis = $this->createRedisMock();
        $redis->expects($this->once())->method('setOption')->with(\Redis::OPT_SERIALIZER, $serializer);

        $this->expectUserDeprecationMessage('Since symfony/redis-messenger 8.3: Setting the "serializer" option of the Redis Messenger transport to another value than 0 (\Redis::SERIALIZER_NONE) is deprecated and will throw in 9.0.');

        Connection::fromDsn($dsn, $options, $redis);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[DataProvider('provideDeprecatedSerializerOption')]
    public function testSettingTheSerializerOfTheClusterExtensionIsDeprecated(string $dsn, array $options, int $serializer)
    {
        $redis = $this->createMock(\RedisCluster::class);
        $redis->expects($this->once())->method('setOption')->with(\Redis::OPT_SERIALIZER, $serializer);

        $this->expectUserDeprecationMessage('Since symfony/redis-messenger 8.3: Setting the "serializer" option of the Redis Messenger transport to another value than 0 (\Redis::SERIALIZER_NONE) is deprecated and will throw in 9.0.');

        Connection::fromDsn($dsn, $options, $redis);
    }

    public static function provideDeprecatedSerializerOption(): iterable
    {
        yield 'PHP in the DSN' => ['redis://localhost/queue?serializer=1', [], \Redis::SERIALIZER_NONE];
        yield 'PHP in the options' => ['redis://localhost/queue', ['serializer' => \Redis::SERIALIZER_PHP], \Redis::SERIALIZER_NONE];
        yield 'igbinary' => ['redis://localhost/queue?serializer=2', [], 2];
        yield 'JSON' => ['redis://localhost/queue?serializer=4', [], \Redis::SERIALIZER_JSON];
    }

    public function testFromDsnWithRedissScheme()
    {
        $redis = $this->createRedisMock();
        $redis->expects($this->once())
            ->method('connect')
            ->with('tls://127.0.0.1', 6379)
            ->willReturn(true);
        $redis
            ->method('isConnected')
            ->willReturnOnConsecutiveCalls(false, true);

        Connection::fromDsn('rediss://127.0.0.1', [], $redis);
    }

    #[DataProvider('provideSentinelDsnSchemes')]
    public function testSentinelOnUnixSocketUsesDsnSchemeForMaster(string $scheme, string $masterHost)
    {
        if (!\function_exists('pcntl_fork') || !class_exists(\RedisSentinel::class)) {
            $this->markTestSkipped('Unix sockets and Redis Sentinel require pcntl and ext-redis 5.2 or higher.');
        }

        $socket = tempnam(sys_get_temp_dir(), 'redis-sentinel-');
        unlink($socket);
        $server = stream_socket_server('unix://'.$socket, $errno, $error);
        if (false === $server) {
            $this->markTestSkipped($error);
        }

        $pid = pcntl_fork();
        if (-1 === $pid) {
            fclose($server);
            unlink($socket);
            $this->markTestSkipped('Cannot fork the fake Redis Sentinel server.');
        }
        if (0 === $pid) {
            $client = stream_socket_accept($server, 5);
            if (false === $client) {
                exit(1);
            }
            fgets($client);
            fwrite($client, "*2\r\n$9\r\n127.0.0.1\r\n$4\r\n6379\r\n");
            fclose($client);
            exit(0);
        }

        try {
            $redis = $this->createMock(\Redis::class);
            $redis->expects($this->once())->method('connect')->with($masterHost, 6379)->willReturn(true);
            $redis->method('isConnected')->willReturnOnConsecutiveCalls(false, true);

            Connection::fromDsn($scheme.':?host['.$socket.':]&sentinel_master=mymaster', [], $redis);
        } finally {
            pcntl_waitpid($pid, $status);
            fclose($server);
            unlink($socket);
        }

        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    public static function provideSentinelDsnSchemes(): iterable
    {
        yield 'TLS' => ['rediss', 'tls://127.0.0.1'];
        yield 'TCP' => ['redis', '127.0.0.1'];
        yield 'Valkey TLS' => ['valkeys', 'tls://127.0.0.1'];
        yield 'Valkey TCP' => ['valkey', '127.0.0.1'];
    }

    public function testFromDsnWithBooleanSslOptions()
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->once())
            ->method('connect')
            ->with('localhost', 6379, 0.0, null, 0, 0.0, ['stream' => ['verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true]])
            ->willReturn(true);
        $redis
            ->method('isConnected')
            ->willReturnOnConsecutiveCalls(false, true);

        Connection::fromDsn('redis://localhost/queue?ssl[verify_peer]=false&ssl[verify_peer_name]=&ssl[SNI_enabled]=1', [], $redis);
    }

    public function testFromDsnWithInvalidSslOption()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "ssl[verify_peer]" of the Redis Messenger transport must be a boolean.');

        Connection::fromDsn('redis://localhost/queue?lazy=1&ssl[verify_peer]=ture');
    }

    public function testFromDsnWithQueryOptions()
    {
        $this->assertEqualsConnection(
            new Connection([
                'stream' => 'queue',
                'group' => 'group1',
                'consumer' => 'consumer1',
                'host' => 'localhost',
                'port' => 6379,
                'stream_max_entries' => 2,
            ], $this->createRedisMock()),
            Connection::fromDsn('redis://localhost/queue/group1/consumer1?stream_max_entries=2', [], $this->createRedisMock())
        );
    }

    public function testFromDsnWithMixDsnQueryOptions()
    {
        $this->assertEqualsConnection(
            Connection::fromDsn('redis://localhost/queue/group1?stream_max_entries=2', ['consumer' => 'specific-consumer'], $this->createRedisMock()),
            Connection::fromDsn('redis://localhost/queue/group1/specific-consumer?stream_max_entries=2', [], $this->createRedisMock())
        );

        $this->assertEqualsConnection(
            Connection::fromDsn('redis://localhost/queue/group1/consumer1', ['consumer' => 'specific-consumer'], $this->createRedisMock()),
            Connection::fromDsn('redis://localhost/queue/group1/consumer1', [], $this->createRedisMock())
        );
    }

    public function testFromDsnWithClusterAlias()
    {
        $this->assertInstanceOf(Connection::class, Connection::fromDsn('redis://localhost/queue?cluster=0', [], $this->createRedisMock()));
    }

    #[DataProvider('provideClusterOption')]
    public function testClusterOptionForcesRedisCluster(string $dsn, array $options)
    {
        $connection = Connection::fromDsn($dsn, ['lazy' => true] + $options);

        $this->assertSame(['localhost:6379'], $this->getInitializerStaticVariables($connection)['hosts']);
    }

    public static function provideClusterOption(): \Generator
    {
        yield 'DSN' => ['redis://localhost/queue?cluster=1', []];
        yield 'options' => ['redis://localhost/queue', ['cluster' => true]];
    }

    #[DataProvider('provideClusterStreamContexts')]
    public function testClusterStreamContext(string $dsn, array $options, array $hosts, ?array $ssl)
    {
        $connection = Connection::fromDsn($dsn, ['lazy' => true] + $options);
        $initializer = $this->getInitializerStaticVariables($connection);

        $this->assertSame($hosts, $initializer['hosts']);
        $this->assertSame($ssl, $initializer['options']['ssl']);
    }

    public static function provideClusterStreamContexts(): \Generator
    {
        yield 'TLS' => ['rediss://node1,rediss://node2:6380', [], ['tls://node1:6379', 'tls://node2:6380'], []];
        yield 'TCP' => ['redis://node1,redis://node2:6380', [], ['node1:6379', 'node2:6380'], null];
        yield 'explicit context' => ['rediss://node1?cluster=1', ['ssl' => ['verify_peer' => true]], ['tls://node1:6379'], ['verify_peer' => true]];
    }

    public function testClusterAndSentinelCannotBeUsedTogether()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot configure Redis Sentinel and Redis Cluster at the same time.');

        Connection::fromDsn('redis://localhost/queue?cluster=1&sentinel=mymaster&lazy=1');
    }

    public function testFromDsnWithRedisSentinelAlias()
    {
        $connection = Connection::fromDsn('redis://localhost/queue?lazy=1&redis_sentinel=mymaster', [], $this->createStub(\Redis::class));

        $initializerProperty = new \ReflectionProperty(Connection::class, 'redisInitializer');
        $initializer = $initializerProperty->getValue($connection);

        $staticVariables = (new \ReflectionFunction($initializer))->getStaticVariables();

        $this->assertSame('mymaster', $staticVariables['sentinelMaster']);
    }

    public function testFromDsnWithSentinelMasterAlias()
    {
        $connection = Connection::fromDsn('redis://localhost/queue?lazy=1&sentinel_master=mymaster', [], $this->createStub(\Redis::class));

        $initializerProperty = new \ReflectionProperty(Connection::class, 'redisInitializer');
        $initializer = $initializerProperty->getValue($connection);

        $staticVariables = (new \ReflectionFunction($initializer))->getStaticVariables();

        $this->assertSame('mymaster', $staticVariables['sentinelMaster']);
    }

    #[DataProvider('provideDsnWithMainHostAndHostList')]
    public function testMainHostIsKeptWhenDsnAlsoListsHosts(string $dsn, array $expectedHosts, string $expectedStream = 'messages')
    {
        $connection = Connection::fromDsn($dsn, ['lazy' => true]);

        $this->assertSame($expectedHosts, $this->getInitializerStaticVariables($connection)['host']);
        $this->assertSame($expectedStream, (new \ReflectionProperty(Connection::class, 'stream'))->getValue($connection));
    }

    public static function provideDsnWithMainHostAndHostList(): \Generator
    {
        $s2 = ['scheme' => 'tcp', 'host' => 's2', 'port' => 26380];

        yield 'main host with a port' => ['redis://s1:26379?host[s2:26380]&sentinel=db', [['scheme' => 'tcp', 'host' => 's1', 'port' => 26379], $s2]];
        yield 'main host without a port' => ['redis://s1/queue?host[s2:26380]&sentinel=db', [['scheme' => 'tcp', 'host' => 's1', 'port' => 6379], $s2], 'queue'];
        yield 'TLS' => ['rediss://s1:26379?host[s2:26380]&sentinel=db', [['scheme' => 'tls', 'host' => 's1', 'port' => 26379], ['scheme' => 'tls'] + $s2]];
        yield 'no main host' => ['redis:?host[s2:26380]&sentinel=db', [$s2]];
        yield 'path without a main host' => ['redis:///queue?host[s2:26380]&sentinel=db', [$s2], 'queue'];
        yield 'password without a main host' => ['redis://pass@?host[s2:26380]&sentinel=db', [$s2]];
    }

    #[DataProvider('provideDsnWithCredentialsAndNoMainHost')]
    public function testCredentialsWithoutMainHost(string $dsn, string|array $expectedAuth)
    {
        $initializer = $this->getInitializerStaticVariables(Connection::fromDsn($dsn, ['lazy' => true]));

        $this->assertSame([['scheme' => 'tcp', 'host' => 's1', 'port' => 26379]], $initializer['host']);
        $this->assertSame($expectedAuth, $initializer['auth']);
        $this->assertSame('sentinel-pass', $initializer['sentinelAuth']);
    }

    public static function provideDsnWithCredentialsAndNoMainHost(): \Generator
    {
        yield 'password with slashes' => ['redis://pass@?host[s1:26379]&sentinel=db&auth=sentinel-pass', 'pass'];
        yield 'user and password with slashes' => ['redis://user:pass@?host[s1:26379]&sentinel=db&auth=sentinel-pass', ['user', 'pass']];
        yield 'password without slashes' => ['redis:pass@?host[s1:26379]&sentinel=db&auth=sentinel-pass', 'pass'];
    }

    #[DataProvider('provideDsnWithoutAnyHost')]
    public function testFromDsnWithoutAnyHost(string $dsn)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Redis DSN: missing host.');

        Connection::fromDsn($dsn, ['lazy' => true]);
    }

    public static function provideDsnWithoutAnyHost(): \Generator
    {
        yield 'no slashes' => ['redis:?dbindex=1'];
        yield 'slashes' => ['redis://?dbindex=1'];
        yield 'password' => ['redis://pass@?dbindex=1'];
    }

    public function testRedisClusterInstanceIsSupported()
    {
        $redis = $this->createRedisMock();
        $this->assertInstanceOf(Connection::class, new Connection([], $redis));
    }

    public function testRedisClusterExceptionsAreWrapped()
    {
        $exception = new \RedisClusterException('Unable to send command to the specified node');
        $redis = $this->createStub(\RedisCluster::class);
        foreach (['xgroup', 'xreadgroup', 'xack', 'xclaim', 'eval', 'xadd', 'xRange', 'xRevRange', 'rawCommand'] as $method) {
            $redis->method($method)->willThrowException($exception);
        }

        $connection = new Connection(['auto_setup' => false], $redis);

        $operations = [
            'setup' => static fn () => $connection->setup(),
            'get' => static fn () => $connection->get(),
            'ack' => static fn () => $connection->ack('1-0'),
            'reject' => static fn () => $connection->reject('1-0'),
            'keepalive' => static fn () => $connection->keepalive('1-0'),
            'add' => static fn () => $connection->add('body', []),
            'add delayed' => static fn () => $connection->add('body', [], 1000),
            'find' => static fn () => $connection->find('1-0'),
            'findAll' => static fn () => $connection->findAll(),
            'findAllInBatches' => static fn () => iterator_to_array($connection->findAllInBatches()),
        ];

        foreach ($operations as $name => $operation) {
            try {
                $operation();
                $this->fail(\sprintf('"%s" should have thrown a TransportException.', $name));
            } catch (TransportException $e) {
                $this->assertSame($exception, $e->getPrevious(), $name);
            }
        }
    }

    public function testPendingScanAdvancesCursorWithoutDuplicates()
    {
        $redis = $this->createRedisMock();
        $redis->method('xpending')->willReturn([]);

        $redis->expects($this->exactly(4))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    // pending scan from '0': returns first pending message
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['100-0' => ['message' => '{"body":"1","headers":[]}']]]],
                    // pending scan advances cursor past '100-0': returns next pending message
                    [['symfony', 'consumer', ['queue' => '100-0'], 1, 1], ['queue' => ['200-0' => ['message' => '{"body":"2","headers":[]}']]]],
                    // pending scan advances cursor past '200-0': no more pending messages
                    [['symfony', 'consumer', ['queue' => '200-0'], 1, 1], []],
                    // fallback to new messages: none available
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], []],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $msg1 = $connection->get();
        $this->assertSame('100-0', $msg1[0]['id']);

        $msg2 = $connection->get();
        $this->assertSame('200-0', $msg2[0]['id']);

        $this->assertNull($connection->get());
    }

    public function testGetReadsThePendingMessagesAgainAfterAFailedRead()
    {
        $redis = $this->createRedisMock();
        $redis->method('xpending')->willReturn([]);

        $redis->expects($this->exactly(3))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    // Redis delivered the message, but the reply was lost
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], new \RedisException('read error on connection')],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['1-0' => ['message' => '{"body":"1","headers":[]}']]]],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return instanceof \Throwable ? throw $return : $return;
            });

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        try {
            $connection->get();
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException) {
        }

        $this->assertSame('1-0', $connection->get()[0]['id']);
    }

    public function testGetReturnsTheMessagesOfAFailedBatchAgain()
    {
        $redis = $this->createRedisMock();
        $redis->method('xpending')->willReturn([]);

        $redis->expects($this->exactly(5))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['1-0' => ['message' => '{"body":"1","headers":[]}']]]],
                    [['symfony', 'consumer', ['queue' => '1-0'], 1, 1], new \RedisException('read error on connection')],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['1-0' => ['message' => '{"body":"1","headers":[]}']]]],
                    [['symfony', 'consumer', ['queue' => '1-0'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], []],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return instanceof \Throwable ? throw $return : $return;
            });

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        try {
            $connection->get(2);
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException) {
        }

        $this->assertSame(['1-0'], array_column($connection->get(2), 'id'));
    }

    public function testGetReadsThePendingMessagesAgainAfterAFailedClaim()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(2))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['redisid-123' => ['message' => '{"body":"1","headers":[]}']]]],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });

        $redis->method('xpending')->willReturnOnConsecutiveCalls(
            [['redisid-123', 'consumer-2', 3600001, 1]],
            // the claim went through, so the message is now pending for this consumer
            [['redisid-123', 'consumer', 10, 2]],
        );

        // Redis claimed the message, but the reply was lost
        $redis->expects($this->once())->method('xclaim')->willThrowException(new \RedisException('read error on connection'));

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        try {
            $connection->get();
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException) {
        }

        $this->assertSame('redisid-123', $connection->get()[0]['id']);
    }

    public function testGetReadsTheMessageAgainAfterAFailedReject()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(2))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['1-0' => ['message' => '{"body":"1","headers":[]}']]]],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['1-0' => ['message' => '{"body":"1","headers":[]}']]]],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });
        $redis->expects($this->once())->method('xack')->willThrowException(new \RedisException('read error on connection'));

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $this->assertSame('1-0', $connection->get()[0]['id']);

        try {
            $connection->reject('1-0');
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException) {
        }

        $this->assertSame('1-0', $connection->get()[0]['id']);
    }

    public function testGetUsesFetchSizeWhenProvided()
    {
        $redis = $this->createRedisMock();
        $redis->method('xpending')->willReturn([]);

        $redis->expects($this->exactly(2))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    // pending scan from '0' with count=1: no pending messages
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    // new messages with fetchSize=5
                    [['symfony', 'consumer', ['queue' => '>'], 5, 1], ['queue' => [
                        '1-0' => ['message' => json_encode(['body' => 'First', 'headers' => []])],
                        '2-0' => ['message' => json_encode(['body' => 'Second', 'headers' => []])],
                    ]]],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $messages = $connection->get(5);

        $this->assertSame('1-0', $messages[0]['id']);
        $this->assertSame('2-0', $messages[1]['id']);
    }

    #[DataProvider('provideAuthDsn')]
    public function testAuth(string|array $expected, string $dsn)
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with($expected)
            ->willReturn(true);

        Connection::fromDsn($dsn, [], $redis);
    }

    public static function provideAuthDsn(): \Generator
    {
        yield 'Password only' => ['password', 'redis://password@localhost/queue'];
        yield 'User and password' => [['user', 'password'], 'redis://user:password@localhost/queue'];
        yield 'User and colon' => ['user', 'redis://user:@localhost/queue'];
        yield 'Colon and password' => ['password', 'redis://:password@localhost/queue'];
        yield 'Colon and falsy password' => ['0', 'redis://:0@localhost/queue'];
    }

    public function testAuthDecodesCredentialsOnce()
    {
        $redis = $this->createRedisMock();
        $redis->expects($this->once())->method('auth')
            ->with(['user%2Fname', 'pass%40word'])
            ->willReturn(true);

        Connection::fromDsn('redis://user%252Fname:pass%2540word@localhost/queue', [], $redis);
    }

    public function testAuthFromOptions()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with('password')
            ->willReturn(true);

        Connection::fromDsn('redis://localhost/queue', ['auth' => 'password'], $redis);
    }

    public function testAuthFromOptionsAndDsn()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with('password2')
            ->willReturn(true);

        Connection::fromDsn('redis://password1@localhost/queue', ['auth' => 'password2'], $redis);
    }

    public function testSentinelUsesAuthOptionWhileMasterPrefersUserInfoAuth()
    {
        $connection = Connection::fromDsn('redis://master-password@localhost/queue?auth=sentinel-password&sentinel=mymaster&lazy=1', [], $this->createStub(\Redis::class));

        $staticVariables = $this->getInitializerStaticVariables($connection);

        $this->assertSame('master-password', $staticVariables['auth']);
        $this->assertSame('sentinel-password', $staticVariables['sentinelAuth']);
    }

    #[DataProvider('provideAuthResolutionMatrix')]
    public function testFromDsnAuthResolutionMatrix(string $dsn, array $options, string|array|null $expectedMasterAuth, string|array|null $expectedSentinelAuth)
    {
        $connection = Connection::fromDsn($dsn, ['lazy' => true] + $options, $this->createStub(\Redis::class));

        $staticVariables = $this->getInitializerStaticVariables($connection);

        $this->assertSame($expectedMasterAuth, $staticVariables['auth']);
        $this->assertSame($expectedSentinelAuth, $staticVariables['sentinelAuth']);
    }

    public static function provideAuthResolutionMatrix(): \Generator
    {
        yield 'userinfo user+pass' => [
            'redis://user:pass@localhost/queue',
            [],
            ['user', 'pass'],
            null,
        ];

        yield 'userinfo with @ + query auth array' => [
            'redis://user@pass@localhost/queue?auth[]=otheruser&auth[]=otherpass',
            [],
            ['otheruser', 'otherpass'],
            null,
        ];

        yield 'query auth array' => [
            'redis://localhost/queue?auth[]=user&auth[]=pass',
            [],
            ['user', 'pass'],
            null,
        ];

        yield 'options auth array' => [
            'redis://localhost/queue',
            ['auth' => ['user', 'pass']],
            ['user', 'pass'],
            null,
        ];

        yield 'query auth beats options auth' => [
            'redis://localhost/queue?auth[]=query-user&auth[]=query-pass',
            ['auth' => ['opt-user', 'opt-pass']],
            ['query-user', 'query-pass'],
            null,
        ];

        yield 'sentinel query auth, master userinfo' => [
            'redis://master-user:master-pass@localhost/queue?sentinel=mymaster&auth[]=sentinel-user&auth[]=sentinel-pass',
            [],
            ['master-user', 'master-pass'],
            ['sentinel-user', 'sentinel-pass'],
        ];

        yield 'sentinel options auth when query missing' => [
            'redis://master-pass@localhost/queue?sentinel=mymaster',
            ['auth' => ['sentinel-user', 'sentinel-pass']],
            'master-pass',
            ['sentinel-user', 'sentinel-pass'],
        ];

        yield 'sentinel query auth beats options auth' => [
            'redis://master-pass@localhost/queue?sentinel=mymaster&auth[]=query-user&auth[]=query-pass',
            ['auth' => ['opt-user', 'opt-pass']],
            'master-pass',
            ['query-user', 'query-pass'],
        ];
    }

    public function testNoAuthWithEmptyPassword()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(0))->method('auth')
            ->with('')
            ->willThrowException(new \RuntimeException());

        Connection::fromDsn('redis://@localhost/queue', [], $redis);
    }

    public function testAuthZeroPassword()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with('0')
            ->willReturn(true);

        Connection::fromDsn('redis://0@localhost/queue', [], $redis);
    }

    public function testFailedAuth()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Redis connection ');
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with('password')
            ->willReturn(false);

        Connection::fromDsn('redis://password@localhost/queue', [], $redis);
    }

    public function testGetPendingMessageFirst()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xreadgroup')
            ->with('symfony', 'consumer', ['queue' => '0'], 1, 1)
            ->willReturn(['queue' => [['message' => '{"body":"1","headers":[]}']]]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $message = $connection->get();

        $this->assertSame(0, $message[0]['id']);
        $this->assertSame([
            'message' => json_encode([
                'body' => '1',
                'headers' => [],
            ]),
        ], $message[0]['data']);
    }

    public function testClaimAbandonedMessageWithRaceCondition()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(3))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    // first call for pending messages
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    // second call because of claimed message (redisid-123)
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    // third call because of no result (other consumer claimed message redisid-123)
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], []],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        $redis->expects($this->once())->method('xpending')->willReturn([[
            0 => 'redisid-123', // message-id
            1 => 'consumer-2', // consumer-name
            2 => 3600001, // idle
        ]]);

        $redis->expects($this->exactly(1))->method('xclaim')
            ->with('queue', 'symfony', 'consumer', 3600000, ['redisid-123'], ['JUSTID'])
            ->willReturn([]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->get();
    }

    public function testClaimAbandonedMessage()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(2))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    // first call for pending messages
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    // second call because of claimed message (redisid-123)
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => [['message' => '{"body":"1","headers":[]}']]]],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        $redis->expects($this->once())->method('xpending')->willReturn([[
            0 => 'redisid-123', // message-id
            1 => 'consumer-2', // consumer-name
            2 => 3600001, // idle
        ]]);

        $redis->expects($this->exactly(1))->method('xclaim')
            ->with('queue', 'symfony', 'consumer', 3600000, ['redisid-123'], ['JUSTID'])
            ->willReturn([]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->get();
    }

    public function testUnexpectedRedisError()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Redis error happens');
        $redis = $this->createRedisMock();
        $redis->expects($this->once())->method('xreadgroup')->willReturn(false);
        $redis->expects($this->once())->method('getLastError')->willReturn('Redis error happens');

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);
        $connection->get();
    }

    public function testReconnectsAfterConnectionLoss()
    {
        $connected = false;
        $calls = 0;
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->exactly(2))->method('connect')->willReturnCallback(static function () use (&$connected) {
            return $connected = true;
        });
        $redis->method('isConnected')->willReturnCallback(static function () use (&$connected) {
            return $connected;
        });
        // like phpredis, the client stays broken until it connects again
        $redis->expects($this->exactly(2))->method('xadd')->willReturnCallback(static function () use (&$connected, &$calls) {
            if (1 === ++$calls) {
                $connected = false;

                throw new \RedisException('Connection lost');
            }

            return $connected ? '1-0' : throw new \RedisException('Redis server localhost:6379 went away');
        });

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        try {
            $connection->add('1', []);
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Connection lost', $e->getMessage());
        }

        $this->assertSame('1-0', $connection->add('2', []));
    }

    public function testFailedConnectionThrowsTransportException()
    {
        $exception = new \RedisException('Connection refused');
        $redis = $this->createMock(\Redis::class);
        $redis->method('isConnected')->willReturn(false);
        $redis->expects($this->once())->method('connect')->willThrowException($exception);

        $connection = Connection::fromDsn('redis://localhost/queue', ['lazy' => true, 'auto_setup' => false], $redis);

        try {
            $connection->add('1', []);
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame($exception, $e->getPrevious());
        }
    }

    public function testMaxEntries()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xadd')
            ->with('queue', '*', ['message' => '{"body":"1","headers":[]}'], 20000, true)
            ->willReturn('1');

        $connection = Connection::fromDsn('redis://localhost/queue?stream_max_entries=20000', [], $redis);
        $connection->add('1', []);
    }

    public function testDeleteAfterAck()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(1);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->ack('1');
    }

    public function testDeleteAfterAckDoesNotFailWhenAlreadyDeleted()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(1);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(0);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->ack('1');
    }

    public function testAckThrowsWhenNotAcknowledged()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(0);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(0);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not acknowledge redis message "1".');
        $connection->ack('1');
    }

    public function testAckDeletesMessageNotInPendingList()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(0);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->ack('1');
    }

    public function testDeleteAfterReject()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(1);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue?delete_after_reject=true', [], $redis);
        $connection->reject('1');
    }

    public function testDeleteAfterRejectDoesNotFailWhenAlreadyDeleted()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(1);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(0);

        $connection = Connection::fromDsn('redis://localhost/queue?delete_after_reject=true', [], $redis);
        $connection->reject('1');
    }

    public function testRejectThrowsWhenNotInPendingList()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(0);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(0);

        $connection = Connection::fromDsn('redis://localhost/queue?delete_after_reject=true', [], $redis);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not reject redis message "1".');
        $connection->reject('1');
    }

    public function testRejectDeletesMessageNotInPendingList()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xack')
            ->with('queue', 'symfony', ['1'])
            ->willReturn(0);
        $redis->expects($this->exactly(1))->method('xdel')
            ->with('queue', ['1'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue?delete_after_reject=true', [], $redis);
        $connection->reject('1');
    }

    public function testLastErrorGetsCleared()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('xadd')->willReturn('0');
        $redis->expects($this->once())->method('xack')->willReturn(0);

        $redis->method('getLastError')->willReturn('xadd error', 'xack error');
        $redis->expects($this->exactly(2))->method('clearLastError');

        $connection = Connection::fromDsn('redis://localhost/messenger-clearlasterror', ['auto_setup' => false], $redis);

        try {
            $connection->add('message', []);
        } catch (TransportException $e) {
        }

        $this->assertSame('xadd error', $e->getMessage());

        try {
            $connection->ack('1');
        } catch (TransportException $e) {
        }

        $this->assertSame('xack error', $e->getMessage());
    }

    public function testGetRunsSetupAgainWhenTheGroupIsGone()
    {
        $groupExists = false;
        $redis = $this->createRedisMock();
        $redis->expects($this->exactly(2))->method('xgroup')
            ->with('CREATE', 'queue', 'symfony', 0, true)
            ->willReturnCallback(static function () use (&$groupExists) {
                return $groupExists = true;
            });
        $redis->method('getLastError')->willReturnCallback(static function () use (&$groupExists) {
            return $groupExists ? null : "NOGROUP No such key 'queue' or consumer group 'symfony' in XREADGROUP with GROUP option";
        });
        $redis->method('xpending')->willReturnCallback(static function () use (&$groupExists) {
            return $groupExists ? [] : false;
        });
        $redis->method('xreadgroup')->willReturnCallback(static function ($group, $consumer, $streams) use (&$groupExists) {
            if (!$groupExists) {
                return false;
            }

            return '>' === $streams['queue'] ? ['queue' => ['1-0' => ['message' => '{"body":"1","headers":[]}']]] : [];
        });

        $connection = Connection::fromDsn('redis://localhost/queue', ['claim_interval' => 0], $redis);
        $this->assertSame('1-0', $connection->get()[0]['id']);

        // the stream and its group are lost, like when Redis restarts without persistence
        $groupExists = false;

        $this->assertSame('1-0', $connection->get()[0]['id']);
    }

    public function testGetDoesNotRunSetupWhenTheGroupIsGoneWithoutAutoSetup()
    {
        $redis = $this->createRedisMock();
        $redis->expects($this->never())->method('xgroup');
        $redis->expects($this->once())->method('xreadgroup')->willReturn(false);
        $redis->method('getLastError')->willReturn("NOGROUP No such key 'queue' or consumer group 'symfony' in XREADGROUP with GROUP option");

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('NOGROUP');
        $connection->get();
    }

    #[DataProvider('provideIdPatterns')]
    public function testAddReturnId(string $expected, int $delay, string $method, string $return)
    {
        $redis = $this->createRedisMock();
        $redis->expects($this->atLeastOnce())->method($method)->willReturn($return);

        $id = Connection::fromDsn('redis://localhost/queue', [], $redis)->add('body', [], $delay);

        $this->assertMatchesRegularExpression($expected, $id);
    }

    public static function provideIdPatterns(): \Generator
    {
        yield 'No delay' => ['/^THE_MESSAGE_ID$/', 0, 'xadd', 'THE_MESSAGE_ID'];

        yield '100ms delay' => ['/^[A-Z\d\/+]+$/i', 100, 'rawCommand', '1'];
    }

    #[Group('integration')]
    public function testInvalidSentinelMasterName()
    {
        if (!$hosts = getenv('REDIS_SENTINEL_HOSTS')) {
            $this->markTestSkipped('REDIS_SENTINEL_HOSTS env var is not defined.');
        }

        if (!getenv('MESSENGER_REDIS_SENTINEL_MASTER')) {
            self::markTestSkipped('Redis sentinel is not configured');
        }

        $dsn = 'redis:?host['.str_replace(' ', ']&host[', $hosts).']';

        try {
            Connection::fromDsn($dsn, ['delete_after_ack' => true, 'sentinel' => getenv('MESSENGER_REDIS_SENTINEL_MASTER')]);
        } catch (\Exception $e) {
            self::markTestSkipped($e->getMessage());
        }

        $uid = random_int(1, \PHP_INT_MAX);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Failed to retrieve master information from sentinel "%s".', $uid));

        Connection::fromDsn(\sprintf('%s/messenger-clearlasterror', $dsn), ['delete_after_ack' => true, 'sentinel' => $uid]);
    }

    public function testFromDsnOnUnixSocketWithUserAndPassword()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with(['user', 'password'])
            ->willReturn(true);

        $this->assertEqualsConnection(
            new Connection([
                'stream' => 'queue',
                'delete_after_ack' => true,
                'host' => '/var/run/redis/redis.sock',
                'port' => 0,
                'auth' => ['user', 'password'],
            ], $redis),
            Connection::fromDsn('redis://user:password@/var/run/redis/redis.sock', ['stream' => 'queue', 'delete_after_ack' => true], $redis)
        );
    }

    public function testFromDsnOnUnixSocketWithPassword()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with('password')
            ->willReturn(true);

        $this->assertEqualsConnection(
            new Connection([
                'stream' => 'queue',
                'delete_after_ack' => true,
                'host' => '/var/run/redis/redis.sock',
                'port' => 0,
                'auth' => 'password',
            ], $redis),
            Connection::fromDsn('redis://password@/var/run/redis/redis.sock', ['stream' => 'queue', 'delete_after_ack' => true], $redis)
        );
    }

    public function testFromDsnOnUnixSocketWithUser()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('auth')
            ->with('user')
            ->willReturn(true);

        $this->assertEqualsConnection(
            new Connection([
                'stream' => 'queue',
                'delete_after_ack' => true,
                'host' => '/var/run/redis/redis.sock',
                'port' => 0,
                'auth' => 'user',
            ], $redis),
            Connection::fromDsn('redis://user:@/var/run/redis/redis.sock', ['stream' => 'queue', 'delete_after_ack' => true], $redis)
        );
    }

    public function testKeepalive()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('eval')
            ->with($this->stringContains('XCLAIM'), ['queue', 'symfony', 'consumer', $id = 'redisid-123', 'JUSTID'], 1)
            ->willReturn([]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->keepalive($id);
    }

    public function testKeepaliveWhenARedisExceptionOccurs()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('eval')
            ->with($this->stringContains('XCLAIM'), ['queue', 'symfony', 'consumer', $id = 'redisid-123', 'JUSTID'], 1)
            ->willThrowException($exception = new \RedisException('Something went wrong '.time()));

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->keepalive($id);
    }

    public function testKeepaliveWhenTheScriptFails()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('eval')->willReturn(false);
        $redis->method('getLastError')->willReturn('ERR Error running script');
        $redis->expects($this->once())->method('clearLastError');

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('ERR Error running script');
        $connection->keepalive('redisid-123');
    }

    public function testKeepaliveWithTooSmallTtl()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->never())->method('eval');

        $connection = Connection::fromDsn('redis://localhost/queue?redeliver_timeout=1', [], $redis);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Redis redeliver_timeout (1s) cannot be smaller than the keepalive interval (5s).');
        $connection->keepalive('redisid-123', 5);
    }

    public function testKeepaliveWithIntervalEqualToTtl()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('eval')
            ->with($this->stringContains('XCLAIM'), ['queue', 'symfony', 'consumer', $id = 'redisid-123', 'JUSTID'], 1)
            ->willReturn([]);

        $connection = Connection::fromDsn('redis://localhost/queue?redeliver_timeout=5', [], $redis);
        $connection->keepalive($id, 5);
    }

    public function testReleaseOnlyReleasesTheMessagesThisConnectionDelivered()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('xreadgroup')
            ->with('symfony', 'consumer', ['queue' => '0'], 1, 1)
            ->willReturn(['queue' => ['redisid-123' => ['message' => '{"body":"1","headers":[]}']]]);
        $redis->expects($this->once())->method('eval')
            ->with($this->stringContains('XCLAIM'), ['queue', 'symfony', 'consumer', 'redisid-123', 'TIME', '0', 'JUSTID'], 1)
            ->willReturn(['redisid-123']);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $connection->get();

        $connection->release('redisid-123');
        $connection->release('redisid-123');
        $connection->release('redisid-456');
    }

    public function testSkipAlreadyInflightPendingMessage()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(5))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    // get #1: pending scan returns msg-A
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['msg-A' => ['message' => '{"body":"1","headers":[]}']]]],
                    // get #2: pending scan from 'msg-A', no more pending
                    [['symfony', 'consumer', ['queue' => 'msg-A'], 1, 1], []],
                    // get #2: claim resets cursor to '0', rescan returns msg-A again — skipped (in-flight)
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['msg-A' => ['message' => '{"body":"1","headers":[]}']]]],
                    // get #2: cursor advances past msg-A, no more pending
                    [['symfony', 'consumer', ['queue' => 'msg-A'], 1, 1], []],
                    // get #2: fallback to new messages
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], []],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });

        $redis->expects($this->once())->method('xpending')
            ->willReturn([[0 => 'other-msg', 1 => 'consumer-2', 2 => 3600001]]);
        $redis->expects($this->once())->method('xclaim')->willReturn([]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->assertSame('msg-A', $connection->get()[0]['id']);

        // msg-A is still in-flight, so when the claim resets the cursor and
        // the rescan encounters msg-A again, it must be skipped
        $this->assertNull($connection->get());
    }

    public function testAckRemovesInflightId()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('xreadgroup')
            ->with('symfony', 'consumer', ['queue' => '0'], 1, 1)
            ->willReturn(['queue' => ['msg-A' => ['message' => '{"body":"1","headers":[]}']]]);

        $redis->expects($this->once())->method('xack')
            ->with('queue', 'symfony', ['msg-A'])
            ->willReturn(1);
        $redis->expects($this->once())->method('xdel')
            ->with('queue', ['msg-A'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $inflightIds = (new \ReflectionClass(Connection::class))->getProperty('inflightIds');

        $msg = $connection->get();
        $this->assertSame('msg-A', $msg[0]['id']);
        $this->assertArrayHasKey('msg-A', $inflightIds->getValue($connection));

        $connection->ack('msg-A');
        $this->assertEmpty($inflightIds->getValue($connection));
    }

    public function testRejectRemovesInflightId()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('xreadgroup')
            ->with('symfony', 'consumer', ['queue' => '0'], 1, 1)
            ->willReturn(['queue' => ['msg-A' => ['message' => '{"body":"1","headers":[]}']]]);

        $redis->expects($this->once())->method('xack')
            ->with('queue', 'symfony', ['msg-A'])
            ->willReturn(1);
        $redis->expects($this->once())->method('xdel')
            ->with('queue', ['msg-A'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue?delete_after_reject=true', [], $redis);

        $inflightIds = (new \ReflectionClass(Connection::class))->getProperty('inflightIds');

        $msg = $connection->get();
        $this->assertSame('msg-A', $msg[0]['id']);
        $this->assertArrayHasKey('msg-A', $inflightIds->getValue($connection));

        $connection->reject('msg-A');
        $this->assertEmpty($inflightIds->getValue($connection));
    }

    public function testClaimCanProcessMultipleMessagesWithinOneInterval()
    {
        $redis = $this->createRedisMock();

        // Flow:
        // get() #1: pending '0' → empty, claim finds claim-1, pending '0' → claim-1
        // ack('claim-1')
        // get() #2: pending 'claim-1' → empty, claim finds claim-2, pending '0' → claim-2
        $redis->expects($this->exactly(4))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['claim-1' => ['message' => '{"body":"1","headers":[]}']]]],
                    [['symfony', 'consumer', ['queue' => 'claim-1'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['claim-2' => ['message' => '{"body":"2","headers":[]}']]]],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });

        $redis->expects($this->exactly(2))->method('xpending')
            ->willReturnOnConsecutiveCalls(
                [[0 => 'claim-1', 1 => 'consumer-2', 2 => 3600001]],
                [[0 => 'claim-2', 1 => 'consumer-2', 2 => 3600001]]
            );

        $redis->expects($this->exactly(2))->method('xclaim')
            ->willReturn([]);

        $redis->expects($this->once())->method('xack')
            ->with('queue', 'symfony', ['claim-1'])
            ->willReturn(1);
        $redis->expects($this->once())->method('xdel')
            ->with('queue', ['claim-1'])
            ->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $msg1 = $connection->get();
        $this->assertSame('claim-1', $msg1[0]['id']);

        $connection->ack('claim-1');

        $msg2 = $connection->get();
        $this->assertSame('claim-2', $msg2[0]['id']);
    }

    public function testClaimIntervalAdvancedOnlyWhenNoClaimableMessages()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(4))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['msg-A' => ['message' => '{"body":"1","headers":[]}']]]],
                    [['symfony', 'consumer', ['queue' => 'msg-A'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], []],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });

        $redis->expects($this->exactly(2))->method('xpending')
            ->willReturnOnConsecutiveCalls(
                [[0 => 'msg-A', 1 => 'consumer-2', 2 => 3600001]],
                []
            );

        $redis->expects($this->once())->method('xclaim')->willReturn([]);
        $redis->expects($this->once())->method('xack')->willReturn(1);
        $redis->expects($this->once())->method('xdel')->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $nextClaimProp = (new \ReflectionClass(Connection::class))->getProperty('nextClaim');

        $this->assertSame(0.0, $nextClaimProp->getValue($connection));

        $msg = $connection->get();
        $this->assertSame('msg-A', $msg[0]['id']);
        $this->assertSame(0.0, $nextClaimProp->getValue($connection));

        $connection->ack('msg-A');

        $this->assertNull($connection->get());
        $this->assertGreaterThan(0.0, $nextClaimProp->getValue($connection));
    }

    public function testClaimSkipsPendingMessagesThatAreStillBeingHandled()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(2))->method('xreadgroup')
            ->with('symfony', 'consumer', ['queue' => '0'], 1, 1)
            ->willReturnOnConsecutiveCalls([], ['queue' => ['3-0' => ['message' => '{"body":"1","headers":[]}']]]);

        $redis->expects($this->once())->method('xpending')->willReturn([
            ['1-0', 'consumer-2', 3599999, 1],
            ['2-0', 'consumer', 3600001, 1],
            ['3-0', 'consumer-3', 3600001, 1],
        ]);

        $redis->expects($this->once())->method('xclaim')
            ->with('queue', 'symfony', 'consumer', 3600000, ['3-0'], ['JUSTID'])
            ->willReturn(['3-0']);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->assertSame('3-0', $connection->get()[0]['id']);
    }

    public function testClaimAdvancesIntervalWhenOldestPendingBelongsToOwnConsumer()
    {
        $redis = $this->createRedisMock();

        // get #1: pending scan from '0' returns msg-A
        // get #2: pending scan from 'msg-A' → empty (cursor exhausted)
        //         claim: xpending returns msg-A owned by OUR consumer → should advance nextClaim, NOT rescan
        //         fallback to new messages: none
        $redis->expects($this->exactly(3))->method('xreadgroup')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [['symfony', 'consumer', ['queue' => '0'], 1, 1], ['queue' => ['msg-A' => ['message' => '{"body":"1","headers":[]}']]]],
                    [['symfony', 'consumer', ['queue' => 'msg-A'], 1, 1], []],
                    [['symfony', 'consumer', ['queue' => '>'], 1, 1], []],
                ];

                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            });

        $redis->expects($this->once())->method('xpending')
            ->willReturn([[0 => 'msg-A', 1 => 'consumer', 2 => 100]]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $nextClaimProp = (new \ReflectionClass(Connection::class))->getProperty('nextClaim');

        $msg = $connection->get();
        $this->assertSame('msg-A', $msg[0]['id']);
        $this->assertSame(0.0, $nextClaimProp->getValue($connection));

        $this->assertNull($connection->get());
        $this->assertGreaterThan(0.0, $nextClaimProp->getValue($connection));
    }

    private function createRedisMock(): MockObject&\Redis
    {
        $redis = $this->createMock(\Redis::class);
        $redis
            ->expects($this->atLeastOnce())
            ->method('connect')
            ->willReturn(true);
        $redis
            ->method('isConnected')
            ->willReturnOnConsecutiveCalls(false, true, true);

        return $redis;
    }

    private function assertEqualsConnection(Connection $expected, $actual)
    {
        $this->assertInstanceOf(Connection::class, $actual);

        foreach ((new \ReflectionClass(Connection::class))->getProperties() as $property) {
            if ('redisInitializer' === $property->getName()) {
                continue;
            }

            $this->assertEquals($property->getValue($expected), $property->getValue($actual));
        }
    }

    private function getInitializerStaticVariables(Connection $connection): array
    {
        $initializerProperty = new \ReflectionProperty(Connection::class, 'redisInitializer');
        $initializer = $initializerProperty->getValue($connection);

        return (new \ReflectionFunction($initializer))->getStaticVariables();
    }

    public function testFindAllReturnsAllMessages()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xRange')
            ->with('queue', '-', '+')
            ->willReturn([
                '1234567890-0' => ['message' => json_encode(['body' => 'test1', 'headers' => []])],
                '1234567890-1' => ['message' => json_encode(['body' => 'test2', 'headers' => []])],
            ]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $messages = $connection->findAll();

        $this->assertCount(2, $messages);
        $this->assertEquals('1234567890-0', $messages[0]['id']);
        $this->assertEquals('1234567890-1', $messages[1]['id']);
        $this->assertArrayHasKey('data', $messages[0]);
        $this->assertArrayHasKey('data', $messages[1]);
    }

    public function testFindAllWithLimit()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xRange')
            ->with('queue', '-', '+', 1)
            ->willReturn([
                '1234567890-0' => ['message' => json_encode(['body' => 'test1', 'headers' => []])],
            ]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $messages = $connection->findAll(1);

        $this->assertCount(1, $messages);
        $this->assertEquals('1234567890-0', $messages[0]['id']);
    }

    public function testFindAllInBatchesReadsTheStreamInBatches()
    {
        $redis = $this->createRedisMock();
        $entries = [];
        foreach (range(0, 149) as $sequence) {
            $entries['1234567890-'.$sequence] = ['message' => json_encode(['body' => (string) $sequence, 'headers' => []])];
        }

        $calls = [];
        $redis->expects($this->once())->method('xRevRange')->with('queue', '+', '-', 1)->willReturn(\array_slice($entries, -1, 1, true));
        $redis->method('xRange')->willReturnCallback(static function (string $stream, string $start, string $end, int $count) use ($entries, &$calls) {
            $calls[] = [$stream, $start, $end, $count];

            return \array_slice($entries, '-' === $start ? 0 : (int) explode('-', $start)[1], $count);
        });

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->assertSame(array_keys($entries), array_column(iterator_to_array($connection->findAllInBatches(), false), 'id'));
        $this->assertSame([['queue', '-', '1234567890-149', 100], ['queue', '1234567890-100', '1234567890-149', 100]], $calls);
    }

    public function testFindAllWhenRedisExceptionOccurs()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xRange')
            ->with('queue', '-', '+')
            ->willThrowException($exception = new \RedisException('Something went wrong'));

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->findAll();
    }

    public function testFindReturnsMessageById()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xRange')
            ->with('queue', '1234567890-0', '1234567890-0', 1)
            ->willReturn([
                '1234567890-0' => ['message' => json_encode(['body' => 'test1', 'headers' => []])],
            ]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $message = $connection->find('1234567890-0');

        $this->assertNotNull($message);
        $this->assertEquals('1234567890-0', $message['id']);
        $this->assertArrayHasKey('data', $message);
    }

    public function testFindReturnsNullForNonExistentMessage()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(1))->method('xRange')
            ->with('queue', '9999999999-0', '9999999999-0', 1)
            ->willReturn([]);

        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);
        $message = $connection->find('9999999999-0');

        $this->assertNull($message);
    }

    public function testFindReturnsNullForInvalidId()
    {
        $connection = Connection::fromDsn('redis://localhost/queue', [], $this->createRedisMock());
        $message = $connection->find(123);

        $this->assertNull($message);
    }

    public function testAddBatch()
    {
        $redis = $this->createRedisMock();
        $commands = [];

        $redis->expects($this->once())->method('pipeline')->willReturnSelf();
        $redis->method('xadd')->willReturnCallback(static function (...$arguments) use (&$commands, $redis) {
            $commands[] = ['xadd', ...$arguments];

            return $redis;
        });
        $redis->method('rawCommand')->willReturnCallback(static function (...$arguments) use (&$commands, $redis) {
            $commands[] = ['rawCommand', ...$arguments];

            return $redis;
        });
        $redis->expects($this->once())->method('exec')->willReturn(['1-0', 1, '1-1']);

        $connection = Connection::fromDsn('redis://localhost/queue?stream_max_entries=20000', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch([
            'a' => ['1', [], 0],
            'b' => ['2', ['foo' => 'bar'], 100],
            'c' => ['3', [], 0],
        ]);

        $this->assertSame([], $exceptions);
        $this->assertSame(['a', 'b', 'c'], array_keys($ids));
        $this->assertSame('1-0', $ids['a']);
        $this->assertSame('1-1', $ids['c']);

        $this->assertCount(3, $commands);
        $this->assertSame(['xadd', 'queue', '*', ['message' => '{"body":"1","headers":[]}'], 20000, true], \array_slice($commands[0], 0, 6));
        $this->assertSame(['xadd', 'queue', '*', ['message' => '{"body":"3","headers":[]}'], 20000, true], \array_slice($commands[2], 0, 6));
        $this->assertSame(['rawCommand', 'ZADD', 'queue__queue', 'NX'], \array_slice($commands[1], 0, 4));
        $this->assertSame(['body' => '2', 'headers' => ['foo' => 'bar'], 'uniqid' => $ids['b']], json_decode($commands[1][5], true));
    }

    public function testAddBatchReportsFailedCommands()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('exec')->willReturn(['1-0', false, '1-2', false, $e = new \RedisException('ERR from the pipeline')]);
        $redis->method('getLastError')->willReturn('WRONGTYPE Operation against a key holding the wrong kind of value');
        $redis->expects($this->once())->method('clearLastError');

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch([
            'a' => ['1', [], 0],
            'b' => ['2', [], 0],
            'c' => ['3', [], 0],
            'd' => ['4', [], 100],
            'e' => ['5', [], 0],
        ]);

        $this->assertSame(['a' => '1-0', 'c' => '1-2'], $ids);
        $this->assertSame(['b', 'd', 'e'], array_keys($exceptions));
        $this->assertContainsOnlyInstancesOf(TransportException::class, $exceptions);
        $this->assertSame('WRONGTYPE Operation against a key holding the wrong kind of value', $exceptions['b']->getMessage());
        $this->assertSame('WRONGTYPE Operation against a key holding the wrong kind of value', $exceptions['d']->getMessage());
        $this->assertSame('ERR from the pipeline', $exceptions['e']->getMessage());
        $this->assertSame($e, $exceptions['e']->getPrevious());
    }

    public function testAddBatchReportsMessagesThatCannotBeEncoded()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('xadd')->with('queue', '*', ['message' => '{"body":"1","headers":[]}'])->willReturnSelf();
        $redis->expects($this->once())->method('exec')->willReturn(['1-0']);

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch([
            'a' => ["\xB1\x31", [], 0],
            'b' => ['1', [], 0],
        ]);

        $this->assertSame(['b' => '1-0'], $ids);
        $this->assertSame(['a'], array_keys($exceptions));
        $this->assertInstanceOf(TransportException::class, $exceptions['a']);
        $this->assertSame('Malformed UTF-8 characters, possibly incorrectly encoded', $exceptions['a']->getMessage());
    }

    #[DataProvider('provideBatchesSplitInPipelines')]
    public function testAddBatchSplitsPipelines(array $messages, array $pipelines)
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(\count($pipelines)))->method('pipeline')->willReturnSelf();
        $redis->expects($this->exactly(\count($pipelines)))->method('exec')->willReturnOnConsecutiveCalls(...array_map(static fn (int $commands) => array_fill(0, $commands, '1-0'), $pipelines));

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch($messages);

        $this->assertCount(\count($messages), $ids);
        $this->assertSame([], $exceptions);
    }

    public static function provideBatchesSplitInPipelines(): iterable
    {
        yield 'by commands' => [array_fill(0, 1001, ['1', [], 0]), [1000, 1]];
        yield 'by size' => [array_fill(0, 3, [str_repeat('a', 400000), [], 0]), [2, 1]];
    }

    public function testAddBatchStopsAtTheFirstFailingPipeline()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->exactly(2))->method('pipeline')->willReturnSelf();
        $redis->expects($this->exactly(2))->method('exec')->willReturnOnConsecutiveCalls(
            array_fill(0, 1000, '1-0'),
            $this->throwException($e = new \RedisException('Connection closed')),
        );
        $redis->method('getMode')->willReturn(\Redis::PIPELINE);
        $redis->expects($this->once())->method('discard');

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch(array_fill(0, 2001, ['1', [], 0]));

        $this->assertSame(range(0, 999), array_keys($ids));
        $this->assertSame(range(1000, 2000), array_keys($exceptions));
        $this->assertContainsOnlyInstancesOf(TransportException::class, $exceptions);
        $this->assertSame('Connection closed', $exceptions[1000]->getMessage());
        $this->assertSame($e, $exceptions[1000]->getPrevious());
        $this->assertSame($exceptions[1000], $exceptions[2000]);
    }

    public function testAddBatchReportsPipelinesWithoutResults()
    {
        $redis = $this->createRedisMock();

        $redis->expects($this->once())->method('exec')->willReturn(false);
        $redis->method('getLastError')->willReturn('Connection lost');
        $redis->expects($this->once())->method('clearLastError');

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch(['a' => ['1', [], 0], 'b' => ['2', [], 0]]);

        $this->assertSame([], $ids);
        $this->assertSame(['a', 'b'], array_keys($exceptions));
        $this->assertInstanceOf(TransportException::class, $exceptions['a']);
        $this->assertSame('Connection lost', $exceptions['a']->getMessage());
        $this->assertSame($exceptions['a'], $exceptions['b']);
    }

    public function testAddBatchOnRedisClusterSendsMessagesOneByOne()
    {
        $redis = $this->createMock(\RedisCluster::class);

        $redis->expects($this->exactly(2))->method('xadd')->willReturnOnConsecutiveCalls('1-0', $this->throwException($e = new \RedisClusterException('Connection lost')));
        $redis->expects($this->once())->method('rawCommand')->with('queue__queue', 'ZADD', 'queue__queue', 'NX')->willReturn(1);

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);

        [$ids, $exceptions] = $connection->addBatch([
            'a' => ['1', [], 0],
            'b' => ['2', [], 100],
            'c' => ['3', [], 0],
            'd' => ['4', [], 0],
        ]);

        $this->assertSame(['a', 'b'], array_keys($ids));
        $this->assertSame('1-0', $ids['a']);
        $this->assertSame(['c', 'd'], array_keys($exceptions));
        $this->assertInstanceOf(TransportException::class, $exceptions['c']);
        $this->assertSame('Connection lost', $exceptions['c']->getMessage());
        $this->assertSame($e, $exceptions['c']->getPrevious());
        $this->assertSame($exceptions['c'], $exceptions['d']);
    }

    public function testRecoveryReportsPendingFailure()
    {
        $redis = $this->createRedisMock();
        $redis->method('rawCommand')->willReturn(0);
        $redis->method('xreadgroup')->willReturn([]);
        $redis->method('xpending')->willReturn(false);
        $redis->method('getLastError')->willReturn('XPENDING failed');
        $redis->expects($this->once())->method('clearLastError');

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('XPENDING failed');
        $connection->get();
    }

    public function testRecoveryReportsClaimFailure()
    {
        $redis = $this->createRedisMock();
        $redis->method('rawCommand')->willReturn(0);
        $redis->method('xreadgroup')->willReturn([]);
        $redis->method('xpending')->willReturn([['1-0', 'other', 3600001]]);
        $redis->method('xclaim')->willReturn(false);
        $redis->method('getLastError')->willReturn('XCLAIM failed');
        $redis->expects($this->once())->method('clearLastError');

        $connection = Connection::fromDsn('redis://localhost/queue', ['auto_setup' => false], $redis);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('XCLAIM failed');
        $connection->get();
    }

    public function testCleanupFailureDoesNotUndoAcknowledgement()
    {
        foreach (['ack', 'reject'] as $method) {
            $redis = $this->createRedisMock();
            $redis->expects($this->once())->method('xack')->willReturn(1);
            $redis->expects($this->once())->method('xdel')->willThrowException(new \RedisException('Connection lost'));

            $connection = Connection::fromDsn('redis://localhost/queue', ['delete_after_ack' => true, 'delete_after_reject' => true], $redis);
            $connection->$method('1');
        }
    }

    public function testSetupReportsGroupCreationFailure()
    {
        $redis = $this->createRedisMock();
        $redis->method('xgroup')->willReturn(false);
        $redis->method('getLastError')->willReturn('OOM command not allowed when used memory > maxmemory.');
        $connection = Connection::fromDsn('redis://localhost/queue', [], $redis);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('OOM command not allowed');

        $connection->setup();
    }

    public function testSetupAcceptsExistingConsumerGroup()
    {
        $redis = $this->createRedisMock();
        $redis->method('xgroup')->willReturn(false);
        $redis->method('getLastError')->willReturn('BUSYGROUP Consumer Group name already exists');
        $redis->expects($this->once())->method('clearLastError');
        $connection = Connection::fromDsn('redis://localhost/queue', ['delete_after_ack' => false, 'delete_after_reject' => false], $redis);

        $connection->setup();
    }
}
