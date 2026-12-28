<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheBundle;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;

class CacheBundleExtensionTest extends TestCase
{
    public function testTheDefaultPoolsAreRegistered()
    {
        $container = $this->createContainerFromFile('cache');

        $this->assertSame(FilesystemAdapter::class, $container->getDefinition('cache.app')->getClass());
        $this->assertTrue($container->getDefinition('cache.app')->isPublic());
        $this->assertTrue($container->getDefinition('cache.system')->isPublic());
        $this->assertSame(TagAwareAdapter::class, $container->getDefinition('cache.app.taggable')->getClass());

        $this->assertTrue($container->hasDefinition('cache.default_marshaller'));
        $this->assertTrue($container->hasDefinition('cache.default_clearer'));
        $this->assertTrue($container->hasDefinition('cache.system_clearer'));
        $this->assertTrue($container->hasDefinition('cache.global_clearer'));
    }

    /**
     * The pools of the sections that use them are declared by the bundles owning those sections.
     */
    #[DataProvider('provideSectionPools')]
    public function testTheSectionPoolsAreNotRegistered(string $id)
    {
        $this->assertFalse($this->createContainerFromFile('cache')->has($id));
    }

    public static function provideSectionPools(): iterable
    {
        yield ['cache.validator'];
        yield ['cache.serializer'];
        yield ['cache.property_info'];
        yield ['cache.property_access'];
        yield ['cache.asset_mapper'];
        yield ['cache.messenger.restart_workers_signal'];
        yield ['cache.scheduler'];
    }

    public function testTheConfiguredPoolsAreRegistered()
    {
        $container = $this->createContainerFromFile('cache');

        $foo = $container->getDefinition('cache.foo');
        $this->assertSame(30, $foo->getTag('cache.pool')[0]['default_lifetime']);

        $bar = $container->getDefinition('cache.bar');
        $this->assertSame(TagAwareAdapter::class, $bar->getClass());
        $this->assertSame('.cache.bar.inner', (string) $bar->getArgument(0));
    }

    #[TestWith(['cache.app.taggable'])]
    #[TestWith(['.cache.foo.taggable'])]
    #[TestWith(['cache.bar'])]
    public function testTheTagAwarePoolsAreReset(string $id)
    {
        $pool = $this->createContainerFromFile('cache')->getDefinition($id);

        $this->assertSame([['method' => 'reset', 'on_shutdown' => 'flag']], $pool->getTag('kernel.reset'));
    }

    #[TestWith(['cache.adapter.mongodb'])]
    #[TestWith(['cache.adapter.mongodb_tag_aware'])]
    public function testTheMongoDbAdaptersUseTheClock(string $id)
    {
        $adapter = $this->createContainerFromFile('cache')->getDefinition($id);

        $this->assertEquals(new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE), $adapter->getArguments()[5] ?? null);
    }

    public function testTheDefaultProviderDeducesTheAdapterFromTheDsn()
    {
        $container = $this->createContainerFromFile('cache_default_provider');

        $app = $container->getDefinition('cache.app');
        $this->assertSame([AbstractAdapter::class, 'createAdapter'], $app->getFactory());

        $connection = $container->getDefinition((string) $app->getArgument(0));
        $this->assertSame([AbstractAdapter::class, 'createConnection'], $connection->getFactory());
        $this->assertStringContainsString('APP_CACHE_DSN', $connection->getArgument(0));

        $this->assertSame('my-app', $container->getParameter('cache.prefix.seed'));
    }

    public function testAPoolCanBeAChildOfAPoolDeclaredByAnotherExtension()
    {
        $container = $this->createContainerFromFile('cache', static function (ContainerBuilder $container) {
            $container->setDefinition('cache.acme', new ChildDefinition('cache.system'))->addTag('cache.pool');
        });

        $this->assertSame($container->getDefinition('cache.system')->getClass(), $container->getDefinition('cache.acme')->getClass());
    }

    public function testCompileTimeOptionsResolveEnvVarsWhileTheProviderStaysDynamic()
    {
        $container = $this->createContainerFromFile('cache_default_provider', static function (ContainerBuilder $container) {
            $container->setParameter('env(CACHE_PREFIX)', 'my-app');
            $container->setParameter('env(CACHE_ADAPTER)', 'cache.adapter.array');
            $container->setParameter('env(CACHE_TAGS)', '0');
            $container->loadFromExtension('cache', [
                'prefix_seed' => '%env(string:CACHE_PREFIX)%',
                'pools' => [
                    'cache.env' => [
                        'adapters' => ['%env(CACHE_ADAPTER)%'],
                        'tags' => '%env(bool:CACHE_TAGS)%',
                    ],
                ],
            ]);
        });

        $this->assertSame('my-app', $container->getParameter('cache.prefix.seed'));
        $this->assertSame(ArrayAdapter::class, $container->getDefinition('cache.env')->getClass());
        $app = $container->getDefinition('cache.app');
        $connection = $container->getDefinition((string) $app->getArgument(0));
        $this->assertSame('%env(APP_CACHE_DSN)%', $container->resolveEnvPlaceholders($connection->getArgument(0)));
    }

    public function testAPoolConfiguredWithADsnIsClearedResetAndPruned()
    {
        $container = $this->createContainerFromFile('cache_default_provider');

        $app = $container->getDefinition('cache.app');
        $this->assertTrue($app->hasMethodCall('setLogger'));
        $this->assertSame(['clearer' => 'cache.default_clearer', 'reset' => 'reset', 'pruneable' => true], array_intersect_key($app->getTag('cache.pool')[0], ['clearer' => 0, 'reset' => 0, 'pruneable' => 0]));
    }

    #[DataProvider('providePoolsWithAProviderOnly')]
    public function testAPoolWithAProviderOnly(string $appAdapter, string $provider, ?string $expectedClass)
    {
        $container = $this->createContainerFromFile('cache', static function (ContainerBuilder $container) use ($appAdapter, $provider) {
            $container->loadFromExtension('cache', ['app' => $appAdapter, 'pools' => ['cache.provider_only' => ['provider' => $provider]]]);
        });

        $pool = $container->getDefinition('cache.provider_only');
        $this->assertSame($expectedClass ? null : [AbstractAdapter::class, 'createAdapter'], $pool->getFactory());
        $this->assertSame($expectedClass ?? AdapterInterface::class, $pool->getClass());
    }

    public static function providePoolsWithAProviderOnly(): iterable
    {
        yield 'DSN' => ['cache.adapter.filesystem', 'redis://localhost', null];
        yield 'DSN of another kind than "cache.app"' => ['cache.adapter.redis', 'sqlite::memory:', null];
        yield 'DSN when "cache.app" is natively tag aware' => ['cache.adapter.redis_tag_aware', 'redis://localhost', RedisTagAwareAdapter::class];
        yield 'connection when "cache.app" takes no provider' => ['cache.adapter.filesystem', 'my_redis', null];
        yield 'DBAL connection' => ['cache.adapter.doctrine_dbal', 'my_connection', DoctrineDbalAdapter::class];
        yield 'PSR-6 pool' => ['cache.adapter.psr6', 'my_pool', ProxyAdapter::class];
    }

    private function createContainerFromFile(string $file, ?\Closure $configure = null): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.debug' => false,
            'kernel.cache_dir' => __DIR__,
            'kernel.share_dir' => __DIR__,
            'kernel.project_dir' => __DIR__,
            'kernel.container_class' => 'testContainer',
            'container.build_id' => 'abc123',
        ]));
        $container->setResourceTracking(false);
        $container->registerExtension(new CacheBundle()->getContainerExtension());
        new PhpFileLoader($container, new FileLocator(__DIR__.'/Fixtures'))->load($file.'.php');
        $configure?->__invoke($container);
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([new ResolveChildDefinitionsPass()]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        return $container;
    }
}
