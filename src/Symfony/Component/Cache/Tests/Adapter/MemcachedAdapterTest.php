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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

#[Group('integration')]
class MemcachedAdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testHasItemReturnsFalseWhenDeferredItemIsExpired' => 'Testing expiration slows down the test suite',
        'testDefaultLifeTime' => 'Testing expiration slows down the test suite',
        'testClearPrefix' => 'Memcached cannot clear by prefix',
        'testClearPrefixWithUnderscore' => 'Memcached cannot clear by prefix',
        'testClearWithInvalidPrefix' => 'Memcached cannot clear by prefix',
    ];

    protected static \Memcached $client;

    public static function setUpBeforeClass(): void
    {
        if (!MemcachedAdapter::isSupported()) {
            self::markTestSkipped('Extension memcached > 3.1.5 required.');
        }
        self::$client = AbstractAdapter::createConnection('memcached://'.getenv('MEMCACHED_HOST'), ['binary_protocol' => false]);
        self::$client->get('foo');
        $code = self::$client->getResultCode();

        if (\Memcached::RES_SUCCESS !== $code && \Memcached::RES_NOTFOUND !== $code) {
            self::markTestSkipped('Memcached error: '.strtolower(self::$client->getResultMessage()));
        }
    }

    public function createCachePool(int $defaultLifetime = 0, ?string $testMethod = null, ?string $namespace = null): CacheItemPoolInterface
    {
        $client = $defaultLifetime ? AbstractAdapter::createConnection('memcached://'.getenv('MEMCACHED_HOST')) : self::$client;

        return new MemcachedAdapter($client, $namespace ?? str_replace('\\', '.', __CLASS__), $defaultLifetime);
    }

    public function testOptions()
    {
        $client = MemcachedAdapter::createConnection([], [
            'libketama_compatible' => false,
            'distribution' => 'modula',
            'compression' => true,
            'serializer' => 'php',
            'hash' => 'md5',
        ]);

        $this->assertSame(\Memcached::SERIALIZER_PHP, $client->getOption(\Memcached::OPT_SERIALIZER));
        $this->assertSame(\Memcached::HASH_MD5, $client->getOption(\Memcached::OPT_HASH));
        $this->assertTrue($client->getOption(\Memcached::OPT_COMPRESSION));
        $this->assertSame(0, $client->getOption(\Memcached::OPT_LIBKETAMA_COMPATIBLE));
        $this->assertSame(\Memcached::DISTRIBUTION_MODULA, $client->getOption(\Memcached::OPT_DISTRIBUTION));
    }

    #[DataProvider('provideBadOptions')]
    public function testBadOptions($name, $value)
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Undefined constant Memcached::');

        MemcachedAdapter::createConnection([], [$name => $value]);
    }

    public static function provideBadOptions(): array
    {
        return [
            ['hash', 'zyx'],
            ['serializer', 'zyx'],
            ['distribution', 'zyx'],
        ];
    }

    public function testDefaultOptions()
    {
        $this->assertTrue(MemcachedAdapter::isSupported());

        $client = MemcachedAdapter::createConnection([]);

        $this->assertTrue($client->getOption(\Memcached::OPT_COMPRESSION));
        $this->assertSame(1, $client->getOption(\Memcached::OPT_BINARY_PROTOCOL));
        $this->assertSame(1, $client->getOption(\Memcached::OPT_TCP_NODELAY));
        $this->assertSame(1, $client->getOption(\Memcached::OPT_LIBKETAMA_COMPATIBLE));
    }

    public function testOptionSerializer()
    {
        if (!\Memcached::HAVE_JSON) {
            $this->markTestSkipped('Memcached::HAVE_JSON required');
        }

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage('MemcachedAdapter: "serializer" option must be "php" or "igbinary".');

        new MemcachedAdapter(MemcachedAdapter::createConnection([], ['serializer' => 'json']));
    }

    #[DataProvider('provideServersSetting')]
    public function testServersSetting(string $dsn, string $host, int $port)
    {
        $client1 = MemcachedAdapter::createConnection($dsn);
        $client2 = MemcachedAdapter::createConnection([$dsn]);
        $client3 = MemcachedAdapter::createConnection([[$host, $port]]);
        $expect = [
            'host' => $host,
            'port' => $port,
        ];

        $f = static fn ($s) => ['host' => $s['host'], 'port' => $s['port']];
        $this->assertSame([$expect], \array_map($f, $client1->getServerList()));
        $this->assertSame([$expect], \array_map($f, $client2->getServerList()));
        $this->assertSame([$expect], \array_map($f, $client3->getServerList()));
    }

    public static function provideServersSetting(): iterable
    {
        yield [
            'memcached://127.0.0.1/50',
            '127.0.0.1',
            11211,
        ];
        yield [
            'memcached://localhost:11222?weight=25',
            'localhost',
            11222,
        ];
        if (filter_var(\ini_get('memcached.use_sasl'), \FILTER_VALIDATE_BOOL)) {
            yield [
                'memcached://user:password@127.0.0.1?weight=50',
                '127.0.0.1',
                11211,
            ];
        }
        yield [
            'memcached:///var/run/memcached.sock?weight=25',
            '/var/run/memcached.sock',
            0,
        ];
        yield [
            'memcached:///var/local/run/memcached.socket?weight=25',
            '/var/local/run/memcached.socket',
            0,
        ];
        if (filter_var(\ini_get('memcached.use_sasl'), \FILTER_VALIDATE_BOOL)) {
            yield [
                'memcached://user:password@/var/local/run/memcached.socket?weight=25',
                '/var/local/run/memcached.socket',
                0,
            ];
        }
    }

    #[RequiresPhpExtension('memcached')]
    public function testOptionsFromDsnWinOverAdditionallyPassedOptions()
    {
        $client = MemcachedAdapter::createConnection('memcached://localhost:11222?retry_timeout=10', [
            \Memcached::OPT_RETRY_TIMEOUT => 8,
        ]);

        $this->assertSame(10, $client->getOption(\Memcached::OPT_RETRY_TIMEOUT));
    }

    #[RequiresPhpExtension('memcached')]
    public function testOptionsFromDsnAndAdditionallyPassedOptionsAreMerged()
    {
        $client = MemcachedAdapter::createConnection('memcached://localhost:11222?socket_recv_size=1&socket_send_size=2', [
            \Memcached::OPT_RETRY_TIMEOUT => 8,
        ]);

        $this->assertSame(1, $client->getOption(\Memcached::OPT_SOCKET_RECV_SIZE));
        $this->assertSame(2, $client->getOption(\Memcached::OPT_SOCKET_SEND_SIZE));
        $this->assertSame(8, $client->getOption(\Memcached::OPT_RETRY_TIMEOUT));
    }

    public function testBooleanOptionsFromDsn()
    {
        $client = MemcachedAdapter::createConnection('memcached://localhost:11222?compression=true&libketama_compatible=true&tcp_nodelay=on&binary_protocol=yes&connect_timeout=500');

        $this->assertTrue($client->getOption(\Memcached::OPT_COMPRESSION));
        $this->assertSame(1, $client->getOption(\Memcached::OPT_LIBKETAMA_COMPATIBLE));
        $this->assertSame(1, $client->getOption(\Memcached::OPT_TCP_NODELAY));
        $this->assertSame(1, $client->getOption(\Memcached::OPT_BINARY_PROTOCOL));
        $this->assertSame(500, $client->getOption(\Memcached::OPT_CONNECT_TIMEOUT));

        $client = MemcachedAdapter::createConnection('memcached://localhost:11222?compression=false&libketama_compatible=0&tcp_nodelay=');

        $this->assertFalse($client->getOption(\Memcached::OPT_COMPRESSION));
        $this->assertSame(0, $client->getOption(\Memcached::OPT_LIBKETAMA_COMPATIBLE));
        $this->assertSame(0, $client->getOption(\Memcached::OPT_TCP_NODELAY));
    }

    public function testConstantNameOptionsFromDsn()
    {
        $client = MemcachedAdapter::createConnection('memcached://localhost:11222?libketama_hash=md5&compression_type=zlib');

        $this->assertSame(\Memcached::HASH_MD5, $client->getOption(\Memcached::OPT_LIBKETAMA_HASH));
        $this->assertSame(\Memcached::COMPRESSION_ZLIB, $client->getOption(\Memcached::OPT_COMPRESSION_TYPE));

        $client = MemcachedAdapter::createConnection('memcached://localhost:11222?compression_type='.\Memcached::COMPRESSION_ZLIB);

        $this->assertSame(\Memcached::COMPRESSION_ZLIB, $client->getOption(\Memcached::OPT_COMPRESSION_TYPE));
    }

    public function testInvalidOptionsFromDsn()
    {
        $cases = [
            'compression=ture' => 'Invalid Memcached DSN: parameter "compression" must be a boolean.',
            'libketama_compatible=2' => 'Invalid Memcached DSN: parameter "libketama_compatible" must be a boolean.',
            'connect_timeout=1s' => 'Invalid Memcached DSN: parameter "connect_timeout" must be an integer.',
            'retry_timeout=' => 'Invalid Memcached DSN: parameter "retry_timeout" must be an integer.',
            'compression_type=foo' => 'Invalid Memcached DSN: parameter "compression_type" must be an integer.',
        ];

        foreach ($cases as $query => $message) {
            try {
                MemcachedAdapter::createConnection('memcached://localhost:11222?'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testClearWithClientPrefixPreservesUnrelatedKeys()
    {
        $client = MemcachedAdapter::createConnection('memcached://'.getenv('MEMCACHED_HOST'), ['binary_protocol' => false]);
        $client->setOption(\Memcached::OPT_PREFIX_KEY, uniqid('pool', true));
        $pool = new MemcachedAdapter($client);
        $key = uniqid('unrelated', true);
        $this->assertTrue(self::$client->set($key, 'saved', 60));

        try {
            $this->assertTrue($pool->clear());
            $this->assertSame('saved', self::$client->get($key));
        } finally {
            self::$client->delete($key);
        }
    }

    public function testClear()
    {
        $this->assertTrue($this->createCachePool()->clear());
    }

    public function testMultiServerDsn()
    {
        $dsn = 'memcached:?host[localhost]&host[localhost:12345]&host[/some/memcached.sock:]=3';
        $client = MemcachedAdapter::createConnection($dsn);

        $expected = [
            0 => [
                'host' => 'localhost',
                'port' => 11211,
                'type' => 'TCP',
            ],
            1 => [
                'host' => 'localhost',
                'port' => 12345,
                'type' => 'TCP',
            ],
            2 => [
                'host' => '/some/memcached.sock',
                'port' => 0,
                'type' => 'SOCKET',
            ],
        ];
        $this->assertSame($expected, $client->getServerList());

        $dsn = 'memcached://localhost?host[foo.bar]=3';
        $client = MemcachedAdapter::createConnection($dsn);

        $expected = [
            0 => [
                'host' => 'localhost',
                'port' => 11211,
                'type' => 'TCP',
            ],
            1 => [
                'host' => 'foo.bar',
                'port' => 11211,
                'type' => 'TCP',
            ],
        ];
        $this->assertSame($expected, $client->getServerList());
    }

    public function testMultiServerDsnWithOptions()
    {
        $client = MemcachedAdapter::createConnection('memcached:?host[localhost]&host[localhost:12345]&retry_timeout=10&prefix_key=app_', [
            \Memcached::OPT_RETRY_TIMEOUT => 8,
            \Memcached::OPT_CONNECT_TIMEOUT => 500,
        ]);

        $this->assertCount(2, $client->getServerList());
        $this->assertSame(10, $client->getOption(\Memcached::OPT_RETRY_TIMEOUT));
        $this->assertSame('app_', $client->getOption(\Memcached::OPT_PREFIX_KEY));
        $this->assertSame(500, $client->getOption(\Memcached::OPT_CONNECT_TIMEOUT));
    }

    public function testMultiServerDsnFollowedByAnotherDsn()
    {
        $client = MemcachedAdapter::createConnection(['memcached:?host[localhost]&host[localhost:12345]', 'memcached://127.0.0.1']);

        $this->assertSame(['127.0.0.1:11211', 'localhost:11211', 'localhost:12345'], \array_map(static fn ($server) => $server['host'].':'.$server['port'], $client->getServerList()));
    }

    public function testKeyEncoding()
    {
        $reservedMemcachedCharacters = " \n\r\t\v\f\0";

        $namespace = $reservedMemcachedCharacters.random_int(0, \PHP_INT_MAX);
        $pool = $this->createCachePool(0, null, $namespace);

        /**
         * Choose a key that is below {@see MemcachedAdapter::$maxIdLength} so that
         * {@see \Symfony\Component\Cache\Traits\AbstractTrait::getId()} does not shorten the key but choose special
         * characters that would be encoded and therefore increase the key length over the Memcached limit.
         */
        // 250 is Memcached’s max key length, 7 bytes for prefix seed
        $key = str_repeat('%', 250 - 7 - \strlen($reservedMemcachedCharacters) - \strlen($namespace)).$reservedMemcachedCharacters;

        self::assertFalse($pool->hasItem($key));

        $item = $pool->getItem($key);
        self::assertFalse($item->isHit());
        self::assertSame($key, $item->getKey());

        self::assertTrue($pool->save($item->set('foobar')));

        self::assertTrue($pool->hasItem($key));
        $item = $pool->getItem($key);
        self::assertTrue($item->isHit());
        self::assertSame($key, $item->getKey());

        self::assertTrue($pool->deleteItem($key));
        self::assertFalse($pool->hasItem($key));
    }

    public function testShutdownResetClosesTheConnections()
    {
        $client = new class extends \Memcached {
            public int $quits = 0;

            public function quit(): bool
            {
                ++$this->quits;

                return parent::quit();
            }
        };
        [$host, $port] = explode(':', getenv('MEMCACHED_HOST')) + [1 => 11211];
        $client->addServer($host, (int) $port);
        $cache = new MemcachedAdapter($client, str_replace('\\', '.', __CLASS__));
        $cache->save($cache->getItem('foo')->set('bar'));

        $cache->reset();
        $this->assertSame(0, $client->quits);

        $cache->reset(true);
        $this->assertSame(1, $client->quits);

        $this->assertSame('bar', $cache->getItem('foo')->get());
    }

    public function testLongKeyWithSlashInHashedId()
    {
        $pool = $this->createCachePool();
        $key = str_repeat('a', 300);

        self::assertTrue($pool->save($pool->getItem($key)->set('foobar')));

        $item = $pool->getItems([$key])->current();
        self::assertTrue($item->isHit());
        self::assertSame('foobar', $item->get());
    }

    public function testLifetimeEndingAfter2038()
    {
        $client = $this->createStub(\Memcached::class);
        $client->method('getOption')->willReturnMap([[\Memcached::OPT_SERIALIZER, \Memcached::SERIALIZER_PHP]]);
        $client->method('getResultCode')->willReturn(\Memcached::RES_SUCCESS);
        $client->method('getMulti')->willReturn([]);
        $client->method('setMulti')->willReturnCallback(static function (array $items, int $expiration) use (&$expirations) {
            $expirations[] = $expiration;

            return true;
        });

        $cache = new MemcachedAdapter($client);
        $cache->save($cache->getItem('foo')->set('bar')->expiresAfter(100 * 365 * 86400));

        $this->assertSame(2147483647, end($expirations));
    }
}
