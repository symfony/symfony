<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Traits;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\Cache\Traits\Redis6Proxy;
use Symfony\Component\Cache\Traits\RedisCluster6Proxy;
use Symfony\Component\Cache\Traits\RedisProxy;
use Symfony\Component\Cache\Traits\RedisProxyTrait;
use Symfony\Component\Cache\Traits\RelayClusterProxy;
use Symfony\Component\Cache\Traits\RelayProxy;
use Symfony\Component\VarExporter\ProxyHelper;

class RedisProxiesTest extends TestCase
{
    #[RequiresPhpExtension('redis')]
    #[TestWith([\Redis::class])]
    #[TestWith([\RedisCluster::class])]
    public function testRedisProxy($class)
    {
        $version = version_compare(phpversion('redis'), '6', '>') ? '6' : '5';
        $proxy = file_get_contents(\dirname(__DIR__, 2)."/Traits/{$class}{$version}Proxy.php");
        $proxy = substr($proxy, 0, 2 + strpos($proxy, '[];'));
        $expected = substr($proxy, 0, 2 + strpos($proxy, '}'));
        $proxyMethods = [];

        foreach ((new \ReflectionClass(\sprintf('Symfony\Component\Cache\Traits\\%s%dProxy', $class, $version)))->getMethods() as $method) {
            if ('reset' === $method->name || method_exists(RedisProxyTrait::class, $method->name) || $method->isInternal()) {
                continue;
            }
            $return = '__construct' === $method->name || $method->getReturnType() instanceof \ReflectionNamedType && 'void' === (string) $method->getReturnType() ? '' : 'return ';
            $proxyMethods[$method->name] = "\n    ".ProxyHelper::exportSignature($method, true, $args)."\n".<<<EOPHP
                    {
                        {$return}\$this->initializeLazyObject()->{$method->name}({$args});
                    }

                EOPHP;
        }

        $methods = [];

        foreach ((new \ReflectionClass($class))->getMethods() as $method) {
            if ('__destruct' === $method->name || 'reset' === $method->name) {
                continue;
            }
            $return = '__construct' === $method->name || $method->getReturnType() instanceof \ReflectionNamedType && 'void' === (string) $method->getReturnType() ? '' : 'return ';
            $methods[$method->name] = "\n    ".ProxyHelper::exportSignature($method, false, $args)."\n".<<<EOPHP
                    {
                        {$return}\$this->initializeLazyObject()->{$method->name}({$args});
                    }

                EOPHP;
        }

        // Proxies can mark more parameters as sensitive than the installed extension does
        foreach ($proxyMethods as $name => $code) {
            $proxyMethods[$name] = preg_replace_callback('/#\[\\\\SensitiveParameter\] (\$\w++)/', static fn ($m) => str_contains($methods[$name] ?? '', $m[0]) ? $m[0] : $m[1], $code);
        }

        uksort($proxyMethods, 'strnatcmp');
        $proxy .= implode('', $proxyMethods)."}\n";

        uksort($methods, 'strnatcmp');
        $expected .= implode('', $methods)."}\n";

        $this->assertSame($expected, $proxy);
    }

    #[RequiresPhpExtension('redis')]
    public function testRedisLazyProxyForwardsNewCommands()
    {
        if (!method_exists(\Redis::class, '_digest')) {
            $this->markTestSkipped('The Redis extension does not support digest commands.');
        }

        $calls = 0;
        $proxy = Redis6Proxy::createLazyProxy(static function () use (&$calls) {
            ++$calls;

            return new class extends \Redis {
                public function __construct()
                {
                }

                public function isConnected(): bool
                {
                    return true;
                }

                public function getMode(): int
                {
                    return \Redis::ATOMIC;
                }

                public function getDbNum(): int
                {
                    return 0;
                }

                public function getLastError(): ?string
                {
                    return null;
                }

                public function _digest($value): string
                {
                    return 'digest:'.$value;
                }
            };
        });

        $this->assertSame(0, $calls);
        $this->assertSame('digest:first', $proxy->_digest('first'));
        $this->assertSame('digest:second', $proxy->_digest('second'));
        $this->assertSame(1, $calls);
    }

    #[RequiresPhpExtension('redis')]
    #[TestWith([false, 2])]
    #[TestWith([true, 1])]
    public function testRedisLazyProxyConnectsAgainWhenServerIsReadOnly(bool $inTransaction, int $expectedConnections)
    {
        $connections = 0;
        $proxy = RedisProxy::createLazyProxy(static function () use (&$connections, $inTransaction) {
            return new class(1 === ++$connections ? "READONLY You can't write against a read only replica." : null, $inTransaction) extends \Redis {
                public function __construct(private ?string $error, private bool $inTransaction)
                {
                }

                public function isConnected(): bool
                {
                    return true;
                }

                public function getMode(): int
                {
                    return $this->inTransaction ? \Redis::MULTI : \Redis::ATOMIC;
                }

                public function getOption($option): mixed
                {
                    return null;
                }

                public function getDbNum(): int
                {
                    return 0;
                }

                public function getLastError(): ?string
                {
                    return $this->error;
                }
            };
        });

        $proxy->isConnected();
        $this->assertSame(1, $connections);

        $proxy->isConnected();
        $this->assertSame($expectedConnections, $connections);
    }

    #[RequiresPhpExtension('redis')]
    public function testRedisClusterLazyProxyForwardsNewCommands()
    {
        if (!method_exists(\RedisCluster::class, '_digest')) {
            $this->markTestSkipped('The Redis extension does not support digest commands.');
        }

        $calls = 0;
        $proxy = RedisCluster6Proxy::createLazyProxy(static function () use (&$calls) {
            ++$calls;

            return new class extends \RedisCluster {
                public function __construct()
                {
                }

                public function _digest($value): string
                {
                    return 'digest:'.$value;
                }
            };
        });

        $this->assertSame(0, $calls);
        $this->assertSame('digest:first', $proxy->_digest('first'));
        $this->assertSame('digest:second', $proxy->_digest('second'));
        $this->assertSame(1, $calls);
    }

    #[RequiresPhpExtension('relay')]
    public function testRelayProxy()
    {
        $proxy = file_get_contents(\dirname(__DIR__, 2).'/Traits/RelayProxy.php');
        $proxy = substr($proxy, 0, 2 + strpos($proxy, '}'));
        $expectedProxy = $proxy;
        $methods = [];
        $expectedMethods = [];

        foreach ((new \ReflectionClass(RelayProxy::class))->getMethods() as $method) {
            if ('reset' === $method->name || method_exists(RedisProxyTrait::class, $method->name) || $method->isInternal()) {
                continue;
            }

            $return = '__construct' === $method->name || $method->getReturnType() instanceof \ReflectionNamedType && 'void' === (string) $method->getReturnType() ? '' : 'return ';
            $expectedMethods[$method->name] = "\n    ".ProxyHelper::exportSignature($method, true, $args)."\n".<<<EOPHP
                    {
                        {$return}\$this->initializeLazyObject()->{$method->name}({$args});
                    }

                EOPHP;
        }

        foreach ((new \ReflectionClass(Relay::class))->getMethods() as $method) {
            if ('__destruct' === $method->name || 'reset' === $method->name || $method->isStatic()) {
                continue;
            }
            $return = '__construct' === $method->name || $method->getReturnType() instanceof \ReflectionNamedType && 'void' === (string) $method->getReturnType() ? '' : 'return ';
            $methods[$method->name] = "\n    ".ProxyHelper::exportSignature($method, false, $args)."\n".<<<EOPHP
                    {
                        {$return}\$this->initializeLazyObject()->{$method->name}({$args});
                    }

                EOPHP;
        }

        uksort($methods, 'strnatcmp');
        $proxy .= implode('', $methods)."}\n";

        uksort($expectedMethods, 'strnatcmp');
        $expectedProxy .= implode('', $expectedMethods)."}\n";

        $this->assertEquals($expectedProxy, $proxy);
    }

    #[RequiresPhpExtension('relay')]
    public function testRelayClusterProxy()
    {
        $proxy = file_get_contents(\dirname(__DIR__, 2).'/Traits/RelayClusterProxy.php');
        $proxy = substr($proxy, 0, 2 + strpos($proxy, '}'));
        $expectedProxy = $proxy;
        $methods = [];
        $expectedMethods = [];

        foreach ((new \ReflectionClass(RelayClusterProxy::class))->getMethods() as $method) {
            if ('reset' === $method->name || method_exists(RedisProxyTrait::class, $method->name) || $method->isInternal()) {
                continue;
            }

            $return = '__construct' === $method->name || $method->getReturnType() instanceof \ReflectionNamedType && 'void' === (string) $method->getReturnType() ? '' : 'return ';
            $expectedMethods[$method->name] = "\n    ".ProxyHelper::exportSignature($method, true, $args)."\n".<<<EOPHP
                    {
                        {$return}\$this->initializeLazyObject()->{$method->name}({$args});
                    }

                EOPHP;
        }

        foreach ((new \ReflectionClass(RelayCluster::class))->getMethods() as $method) {
            if ('__destruct' === $method->name || 'reset' === $method->name || $method->isStatic()) {
                continue;
            }
            $return = '__construct' === $method->name || $method->getReturnType() instanceof \ReflectionNamedType && 'void' === (string) $method->getReturnType() ? '' : 'return ';
            $methods[$method->name] = "\n    ".ProxyHelper::exportSignature($method, false, $args)."\n".<<<EOPHP
                    {
                        {$return}\$this->initializeLazyObject()->{$method->name}({$args});
                    }

                EOPHP;
        }

        uksort($methods, 'strnatcmp');
        $proxy .= implode('', $methods)."}\n";

        uksort($expectedMethods, 'strnatcmp');
        $expectedProxy .= implode('', $expectedMethods)."}\n";

        $this->assertEquals($expectedProxy, $proxy);
    }

    #[RequiresPhpExtension('relay')]
    public function testCreateLazyRelayProxy()
    {
        $proxy = RelayProxy::createLazyProxy(static fn () => throw new \LogicException('The proxy should not be initialized.'));

        $this->assertFalse($proxy->isLazyObjectInitialized());
    }
}
