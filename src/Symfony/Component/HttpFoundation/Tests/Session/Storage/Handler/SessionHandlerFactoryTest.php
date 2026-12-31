<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Storage\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Traits\RelayClusterProxy;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\SessionHandlerFactory;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;

/**
 * Test class for SessionHandlerFactory.
 *
 * @author Simon <simon.chrzanowski@quentic.com>
 */
#[PreserveGlobalState(false)]
#[RunTestsInSeparateProcesses]
class SessionHandlerFactoryTest extends TestCase
{
    #[DataProvider('provideConnectionDSN')]
    public function testCreateFileHandler(string $connectionDSN, string $expectedPath, string $expectedHandlerType)
    {
        $handler = SessionHandlerFactory::createHandler($connectionDSN);

        $this->assertInstanceOf($expectedHandlerType, $handler);
        $this->assertEquals($expectedPath, \ini_get('session.save_path'));
    }

    public static function provideConnectionDSN(): array
    {
        $base = sys_get_temp_dir().'/sf_http-foundation_'.hash('xxh32', __FILE__);

        return [
            'native file handler using save_path from php.ini' => ['connectionDSN' => 'file://', 'expectedPath' => \ini_get('session.save_path'), 'expectedHandlerType' => StrictSessionHandler::class],
            'native file handler using provided save_path' => ['connectionDSN' => 'file://'.$base.'/session/storage', 'expectedPath' => $base.'/session/storage', 'expectedHandlerType' => StrictSessionHandler::class],
        ];
    }

    #[RequiresPhpExtension('redis')]
    public function testCreateRedisHandlerFromConnectionObject()
    {
        $handler = SessionHandlerFactory::createHandler($this->createStub(\Redis::class));
        $this->assertInstanceOf(RedisSessionHandler::class, $handler);
    }

    #[RequiresPhpExtension('relay')]
    public function testCreateRedisHandlerFromRelayClusterConnectionObject()
    {
        $handler = SessionHandlerFactory::createHandler((new \ReflectionClass(\Relay\Cluster::class))->newInstanceWithoutConstructor());
        $this->assertInstanceOf(RedisSessionHandler::class, $handler);
    }

    #[RequiresPhpExtension('relay')]
    public function testCreateRedisHandlerFromRelayClusterDsn()
    {
        if (!class_exists(RelayClusterProxy::class)) {
            $this->markTestSkipped('symfony/cache 7.3 or higher is required.');
        }

        $handler = SessionHandlerFactory::createHandler('redis://localhost?redis_cluster=1&class=Relay\Cluster');
        $this->assertInstanceOf(RedisSessionHandler::class, $handler);
    }

    #[RequiresPhpExtension('redis')]
    public function testCreateRedisHandlerFromDsn()
    {
        $handler = SessionHandlerFactory::createHandler('redis://localhost?prefix=foo&ttl=3600&ignored=bar');
        $this->assertInstanceOf(RedisSessionHandler::class, $handler);

        $reflection = new \ReflectionObject($handler);

        $prefixProperty = $reflection->getProperty('prefix');
        $this->assertSame('foo', $prefixProperty->getValue($handler));

        $ttlProperty = $reflection->getProperty('ttl');
        $this->assertSame(3600, $ttlProperty->getValue($handler));

        $handler = SessionHandlerFactory::createHandler('redis://localhost?prefix=foo&ttl=3600&ignored=bar', ['ttl' => static fn () => 123]);

        $this->assertInstanceOf(\Closure::class, $reflection->getProperty('ttl')->getValue($handler));
    }

    #[RequiresPhpExtension('redis')]
    #[DataProvider('provideRedisDsnWithOptions')]
    public function testOptionsOfRedisDsn(string $dsn, string $expectedPrefix, int $expectedTtl)
    {
        $handler = SessionHandlerFactory::createHandler($dsn, ['prefix' => 'default', 'ttl' => 60]);

        $this->assertSame($expectedPrefix, (new \ReflectionProperty(RedisSessionHandler::class, 'prefix'))->getValue($handler));
        $this->assertEquals($expectedTtl, (new \ReflectionProperty(RedisSessionHandler::class, 'ttl'))->getValue($handler));
    }

    public static function provideRedisDsnWithOptions(): iterable
    {
        yield 'host' => ['redis://localhost?prefix=foo&ttl=3600', 'foo', 3600];
        yield 'host without options' => ['redis://localhost', 'default', 60];
        yield 'host with a fragment' => ['redis://localhost?ttl=3600&prefix=foo#bar', 'foo', 3600];
        yield 'socket' => ['redis:///var/run/redis.sock?prefix=foo&ttl=3600', 'foo', 3600];
        yield 'socket without options' => ['redis:///var/run/redis.sock', 'default', 60];
        yield 'socket with a password' => ['redis://pass@/var/run/redis.sock?prefix=foo&ttl=3600', 'foo', 3600];
        yield 'list of hosts' => ['redis:?host[localhost]&prefix=foo&ttl=3600', 'foo', 3600];
    }

    #[RequiresPhpExtension('pdo')]
    public function testOptionsOfSqliteDsn()
    {
        $handler = SessionHandlerFactory::createHandler('sqlite:///sessions.db?db_table=foo&ttl=3600', ['db_table' => 'default', 'ttl' => 60]);

        $this->assertInstanceOf(PdoSessionHandler::class, $handler);
        $this->assertSame('foo', (new \ReflectionProperty(PdoSessionHandler::class, 'table'))->getValue($handler));
        $this->assertEquals(3600, (new \ReflectionProperty(PdoSessionHandler::class, 'ttl'))->getValue($handler));
    }

    public function testCredentialsAreNotExposedInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['redis://s3cr3t@localhost:999999', 'redis://localhost?auth=s3cr3t&host=foo'] as $dsn) {
                try {
                    SessionHandlerFactory::createHandler($dsn, []);
                    $this->fail('An exception should have been thrown.');
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testCreateHandlerWithUnsupportedDsnDoesNotLeakCredentials()
    {
        try {
            SessionHandlerFactory::createHandler('unsupported://user:s3cr3t@localhost');
            $this->fail('An exception should have been thrown.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('No session handler supports the given DSN.', $e->getMessage());
            $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }
}
