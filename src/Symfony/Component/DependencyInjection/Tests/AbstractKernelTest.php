<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\BundleInterface;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Service\ShutdownInterface;

class AbstractKernelTestToStringGadget
{
    public static bool $fired = false;

    public function __toString(): string
    {
        self::$fired = true;

        return 'test';
    }
}

class AbstractKernelTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/sf_abstract_kernel_test';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->varDir);
    }

    public function testBootBuildsAndCachesContainer()
    {
        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertInstanceOf(ContainerInterface::class, $kernel->getContainer());
        $this->assertSame('test', $kernel->getContainer()->getParameter('kernel.environment'));
        $this->assertTrue($kernel->getContainer()->getParameter('kernel.debug'));
    }

    public function testBootIsIdempotent()
    {
        $kernel = $this->createKernel();
        $kernel->boot();
        $container1 = $kernel->getContainer();

        $kernel->boot();
        $this->assertSame($container1, $kernel->getContainer());
    }

    public function testShutdownClearsContainer()
    {
        $kernel = $this->createKernel();
        $kernel->boot();
        $kernel->shutdown();

        $this->expectException(\LogicException::class);
        $kernel->getContainer();
    }

    public function testRebootAfterShutdown()
    {
        $kernel = $this->createKernel();
        $kernel->boot();
        $class1 = $kernel->getContainer()::class;

        $kernel->shutdown();
        $kernel->boot();

        $this->assertSame($class1, $kernel->getContainer()::class);
    }

    public function testContainerIsCachedOnDisk()
    {
        $kernel = $this->createKernel();
        $kernel->boot();
        $class = $kernel->getContainer()::class;
        $kernel->shutdown();

        $kernel2 = $this->createKernel();
        $kernel2->boot();
        $this->assertSame($class, $kernel2->getContainer()::class);
    }

    public function testGetContainerThrowsBeforeBoot()
    {
        $kernel = $this->createKernel();

        $this->expectException(\LogicException::class);
        $kernel->getContainer();
    }

    public function testGetEnvironmentAndDebug()
    {
        $kernel = $this->createKernel('prod', false);
        $this->assertSame('prod', $kernel->getEnvironment());
        $this->assertFalse($kernel->isDebug());
    }

    public function testEmptyEnvironmentThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createKernel('');
    }

    public function testBuildHookIsCalled()
    {
        $kernel = new BuildHookKernel('test', true);
        $kernel->boot();
        $this->assertTrue($kernel->getContainer()->getParameter('build_hook_called'));
    }

    public function testKernelParametersAreSet()
    {
        $kernel = $this->createKernel();
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertTrue($container->hasParameter('kernel.project_dir'));
        $this->assertSame('test', $container->getParameter('kernel.environment'));
        $this->assertTrue($container->getParameter('kernel.debug'));
        $this->assertTrue($container->hasParameter('kernel.build_dir'));
        $this->assertTrue($container->hasParameter('kernel.cache_dir'));
        $this->assertTrue($container->hasParameter('kernel.logs_dir'));
        $this->assertTrue($container->hasParameter('kernel.container_class'));
        $this->assertSame([], $container->getParameter('kernel.bundles'));
        $this->assertSame([], $container->getParameter('kernel.bundles_metadata'));
    }

    public function testProjectDirContainingAPercentSign()
    {
        // two percent signs are required: "%2Fother%" is what the parameter bag reads as a reference
        $this->varDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_percent_my%2Fother%2Fbranch';
        @mkdir($this->varDir, 0o777, true);

        $kernel = new PercentProjectDirKernel('percent', true, $this->varDir);
        $kernel->boot();

        $container = $kernel->getContainer();
        $this->assertSame(realpath($this->varDir), $container->getParameter('kernel.project_dir'));
        $this->assertSame(realpath($this->varDir).'/config', $container->getParameter('percent.interpolated'));
    }

    public function testKernelIsSyntheticService()
    {
        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertSame($kernel, $kernel->getContainer()->get('kernel'));
    }

    public function testClone()
    {
        $kernel = $this->createKernel();
        $kernel->boot();

        $clone = clone $kernel;

        $this->assertFalse($clone->isBooted());
        $this->expectException(\LogicException::class);
        $clone->getContainer();
    }

    public function testSerialize()
    {
        $kernel = new TestKernel('test', true);

        $unserialized = unserialize(serialize($kernel));

        $this->assertSame('test', $unserialized->getEnvironment());
        $this->assertTrue($unserialized->isDebug());
    }

    public function testUnserializeRejectsStringableEnvironment()
    {
        $data = ['environment' => new AbstractKernelTestToStringGadget(), 'debug' => true];
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(TestKernel::class), TestKernel::class, \count($data));
        foreach ($data as $key => $value) {
            $payload .= serialize($key).serialize($value);
        }
        $payload .= '}';
        AbstractKernelTestToStringGadget::$fired = false;

        try {
            unserialize($payload);
            $this->fail('Expected BadMethodCallException.');
        } catch (\BadMethodCallException $e) {
        }

        $this->assertFalse(AbstractKernelTestToStringGadget::$fired, '__toString gadget must not fire during unserialize');
    }

    public function testBootSetsContainerOnBundles()
    {
        $bundle = $this->createMock(BundleInterface::class);
        $bundle->method('getName')->willReturn('TestBundle');
        $bundle->expects($this->once())->method('boot');
        $bundle->expects($this->atLeastOnce())
            ->method('setContainer')
            ->with($this->isInstanceOf(ContainerInterface::class));

        $kernel = $this->createKernelWithBundles([$bundle]);
        $kernel->boot();
    }

    public function testShutdownDestroysServicesThatReferenceTheContainer()
    {
        $kernel = new ContainerReferencingKernel('test', true, $this->varDir);
        $kernel->boot();
        $kernel->getContainer()->get('container_referencing');
        ContainerReferencingService::$destructed = false;

        $gcEnabled = gc_enabled();
        gc_disable();

        try {
            $kernel->shutdown();

            $this->assertTrue(ContainerReferencingService::$destructed);
        } finally {
            if ($gcEnabled) {
                gc_enable();
            }
        }
    }

    public function testShutdownDoesNotCollectCycles()
    {
        $kernel = new SelfReferencingKernel('test', true, $this->varDir);
        $kernel->boot();
        $kernel->getContainer()->get('self_referencing');
        SelfReferencingService::$destructed = false;

        $gcEnabled = gc_enabled();
        gc_disable();

        try {
            $kernel->shutdown();

            $this->assertFalse(SelfReferencingService::$destructed);

            gc_collect_cycles();

            $this->assertTrue(SelfReferencingService::$destructed);
        } finally {
            if ($gcEnabled) {
                gc_enable();
            }
        }
    }

    public function testShutdownDestroysServicesWhileTheContainerIsStillReferenced()
    {
        $kernel = new ContainerReferencingKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();
        $container->get('container_referencing');
        ContainerReferencingService::$destructed = false;

        $gcEnabled = gc_enabled();
        gc_disable();

        try {
            $kernel->shutdown();

            $this->assertTrue(ContainerReferencingService::$destructed);
            $this->assertFalse($container->initialized('container_referencing'));
        } finally {
            if ($gcEnabled) {
                gc_enable();
            }
        }
    }

    #[TestWith([ResettableKernelContainer::class, false])]
    #[TestWith([ShutdownAwareKernelContainer::class, true])]
    #[TestWith([Container::class, true])]
    public function testShutdownPassesFlagOnlyToSupportedContainers(string $containerClass, bool $shutdownAware)
    {
        $container = $this->createMock($containerClass);
        $container->expects($this->once())->method('reset')->willReturnCallback(static function (...$arguments) use ($shutdownAware) {
            self::assertSame($shutdownAware ? [true] : [], $arguments);
        });
        $kernel = $this->createKernel();
        $kernel->boot();
        (new \ReflectionProperty(AbstractKernel::class, 'container'))->setValue($kernel, $container);

        $kernel->shutdown();
    }

    public function testShutdownCallsShutdownOnBundles()
    {
        $bundle = $this->createMock(BundleInterface::class);
        $bundle->method('getName')->willReturn('TestBundle');
        $bundle->expects($this->once())->method('shutdown');
        $bundle->expects($this->exactly(2))
            ->method('setContainer')
            ->willReturnCallback(function ($container) {
                if (null !== $container) {
                    $this->assertInstanceOf(ContainerInterface::class, $container);
                }
            });

        $kernel = $this->createKernelWithBundles([$bundle]);
        $kernel->boot();
        $kernel->shutdown();
    }

    public function testGetBundlesAndGetBundle()
    {
        $bundle = $this->createStub(BundleInterface::class);
        $bundle->method('getName')->willReturn('FooBundle');

        $kernel = $this->createKernelWithBundles([$bundle]);
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $this->assertSame($bundle, $kernel->getBundle('FooBundle'));
    }

    public function testGetBundleThrowsOnUnknownBundle()
    {
        $kernel = $this->createKernel();
        $kernel->boot();

        $this->expectException(\InvalidArgumentException::class);
        $kernel->getBundle('NonExistentBundle');
    }

    public function testDuplicateBundleNameThrows()
    {
        $bundle1 = $this->createStub(BundleInterface::class);
        $bundle1->method('getName')->willReturn('DuplicateName');
        $bundle2 = $this->createStub(BundleInterface::class);
        $bundle2->method('getName')->willReturn('DuplicateName');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Trying to register two bundles with the same name "DuplicateName"');

        $kernel = $this->createKernelWithBundles([$bundle1, $bundle2]);
        $kernel->boot();
    }

    public function testBundleKernelParameters()
    {
        $bundle = new TestAbstractBundle();

        $kernel = $this->createKernelWithBundles([$bundle]);
        $kernel->boot();

        $container = $kernel->getContainer();
        $bundles = $container->getParameter('kernel.bundles');
        $metadata = $container->getParameter('kernel.bundles_metadata');

        $this->assertArrayHasKey('TestAbstractBundle', $bundles);
        $this->assertSame(TestAbstractBundle::class, $bundles['TestAbstractBundle']);
        $this->assertArrayHasKey('TestAbstractBundle', $metadata);
        $this->assertArrayHasKey('path', $metadata['TestAbstractBundle']);
    }

    public function testGetStartTime()
    {
        $kernel = $this->createKernel('test', false);
        $this->assertSame(-\INF, $kernel->getStartTime());
    }

    public function testContainerClassValidity()
    {
        $this->expectException(\InvalidArgumentException::class);
        $kernel = $this->createKernel('test.env');
        $kernel->boot();
    }

    public function testRegisterBundlesFromFile()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $this->assertInstanceOf(TestAbstractBundle::class, $kernel->getBundle('TestAbstractBundle'));
    }

    public function testRegisterBundlesRespectsEnvironment()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'dev\' => true]];');

        $kernel = $this->createKernel('prod');
        $kernel->boot();

        $this->assertCount(0, $kernel->getBundles());
    }

    public function testOverriddenBuildContainerCallingParentTracksTheBundlesFileOfTheKernel()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/etc', 0o777, true);
        file_put_contents($dir.'/etc/bundles.php', '<?php return [];');

        $container = (new ParentBuildContainerKernel('test', true, $dir))->getTestContainerBuilder();

        $this->assertContains(realpath($dir.'/etc/bundles.php'), array_map('strval', $container->getResources()));
    }

    public function testBundleCacheIsNotUsedInDebugWhenNotFresh()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $kernel->shutdown();

        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true], '.ChildBundle::class.'::class => [\'all\' => true]];');

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertCount(2, $kernel->getBundles());
    }

    public function testBundleCacheIsUsedInDebugWhenFresh()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $kernel->shutdown();

        // Modify bundles.php but backdate it so the cache file remains newer
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true], '.ChildBundle::class.'::class => [\'all\' => true]];');
        touch($dir.'/config/bundles.php', time() - 10);

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles(), 'Bundle cache should be used in debug mode when cache is newer than bundles.php');
    }

    public function testBundleCacheIsNotUsedInDebugWhenTheContainerIsStale()
    {
        // a project of its own, as the freshness of a container is remembered for the whole process
        $dir = $this->varDir.'/stale_container';
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');
        touch($dir.'/config/bundles.php', time() - 10);
        file_put_contents($dir.'/config/services.yaml', '');

        $kernel = new TestKernel('test', true, $dir);
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $kernel->shutdown();

        // the cached list misses a bundle, as when the class of an optional required bundle appeared since it was dumped
        file_put_contents($kernel->getBuildDir().'/'.$kernel->getTestContainerClass().'.bundles.php', '<?php return [[], []];');
        touch($dir.'/config/services.yaml', time() + 10);

        $kernel = new TestKernel('test', true, $dir);
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
    }

    public function testBootThrowsAgainWhenRebuildingStaleContainerFails()
    {
        $dir = $this->varDir.'/failing_rebuild';

        $kernel = new BuildCallbackKernel('test', true, $dir);
        $kernel->boot();
        $this->assertTrue(unlink($kernel->getBuildDir().'/'.$kernel->getTestContainerClass().'.php.meta'));

        $kernel = new BuildCallbackKernel('test', true, $dir, static function () { throw new \RuntimeException('Container build failed'); });

        try {
            $kernel->boot();
        } catch (\RuntimeException) {
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Container build failed');

        $kernel->boot();
    }

    public function testBundleCacheIsUsedInNoDebug()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $kernel->shutdown();

        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true], '.ChildBundle::class.'::class => [\'all\' => true]];');

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles(), 'Bundle cache should be used in non-debug mode even when bundles.php changes');
    }

    public function testBundleCacheStaysPopulatedWhenContainerIsRebuilt()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');
        touch($dir.'/config/bundles.php', time() - 10);

        $kernel = $this->createKernel();
        @mkdir($kernel->getBuildDir(), 0o777, true);
        file_put_contents($kernel->getBuildDir().'/'.$kernel->getTestContainerClass().'.bundles.php', '<?php return [[\'TestAbstractBundle\' => \'Symfony\\\\Component\\\\DependencyInjection\\\\Tests\\\\TestAbstractBundle\'], []];');

        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $kernel->shutdown();

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertCount(1, $kernel->getBundles());
        $this->assertSame([TestAbstractBundle::class], array_values($kernel->getContainer()->getParameter('kernel.bundles')));
    }

    public function testBundlesCacheDumpedByAnOlderVersionIsIgnored()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return ['.TestAbstractBundle::class.'::class => [\'all\' => true]];');
        touch($dir.'/config/bundles.php', time() - 10);

        $kernel = $this->createKernel();
        @mkdir($kernel->getBuildDir(), 0o777, true);
        file_put_contents($kernel->getBuildDir().'/'.$kernel->getTestContainerClass().'.bundles.php', '<?php return [\'TestAbstractBundle\' => new \\'.TestAbstractBundle::class.'()];');

        $kernel->boot();

        $this->assertSame(['TestAbstractBundle'], array_keys($kernel->getBundles()));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testRegisteringABundleWithConstructorParametersIsDeprecated()
    {
        $kernel = new CustomBundlesKernel('test', true, $this->varDir, [new OptionalArgumentBundle('custom')]);

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/dependency-injection 8.3: Registering bundles that have constructor parameters is deprecated, remove the parameters of "%s::__construct()" and use the configuration of the bundle or container parameters instead.', OptionalArgumentBundle::class));
        $kernel->boot();

        $this->assertSame('custom', current($kernel->getBundles())->argument);
    }

    public function testBundlesWithNothingToDoAtRuntimeAreInstantiatedOnDemand()
    {
        $this->writeBundlesFile([LazyBundle::class, BootingBundle::class]);

        $kernel = $this->createKernel('test', false);
        $kernel->boot();
        $kernel->shutdown();

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $this->assertSame(['BootingBundle'], array_keys($kernel->getInstantiatedBundles()));
        $this->assertSame(['LazyBundle', 'BootingBundle'], array_keys($kernel->getBundles()));
        $this->assertInstanceOf(LazyBundle::class, $kernel->getBundles()['LazyBundle']);
    }

    public function testBundlesWithSomethingToDoAtRuntimeAreInstantiatedOnBoot()
    {
        $this->writeBundlesFile([LazyBundle::class, BootingBundle::class, ShuttingDownBundle::class, ContainerAwareBundle::class, ConstructedBundle::class]);

        $kernel = $this->createKernel('test', false);
        $kernel->boot();
        $kernel->shutdown();

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $this->assertSame(['BootingBundle', 'ShuttingDownBundle', 'ContainerAwareBundle', 'ConstructedBundle'], array_keys($kernel->getInstantiatedBundles()));
    }

    public function testCachedBundlesFileOnlyInstantiatesWhatIsNeededAtRuntime()
    {
        $this->writeBundlesFile([LazyBundle::class, BootingBundle::class]);

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $code = file_get_contents($kernel->getBuildDir().'/'.$kernel->getTestContainerClass().'.bundles.php');

        $this->assertStringContainsString(\sprintf("'BootingBundle' => new \\%s(),", BootingBundle::class), $code);
        $this->assertStringNotContainsString('new \\'.LazyBundle::class, $code);
        $this->assertStringContainsString(var_export(LazyBundle::class, true), $code);
    }

    public function testLazyBundleIsGivenTheContainerAndKeptAround()
    {
        $this->writeBundlesFile([LazyBundle::class]);

        $kernel = $this->createKernel('test', false);
        $kernel->boot();
        $kernel->shutdown();

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $bundle = $kernel->getBundle('LazyBundle');

        $this->assertSame($kernel->getContainer(), $bundle->getBoundContainer());
        $this->assertSame($bundle, $kernel->getBundle('LazyBundle'));
        $this->assertSame($bundle, $kernel->getBundles()['LazyBundle']);
    }

    public function testLazyBundleIsRegisteredInTheContainerParameters()
    {
        $this->writeBundlesFile([LazyBundle::class]);

        $kernel = $this->createKernel('test', false);
        $kernel->boot();

        $container = $kernel->getContainer();

        $this->assertSame(['LazyBundle' => LazyBundle::class], $container->getParameter('kernel.bundles'));
        $this->assertArrayHasKey('path', $container->getParameter('kernel.bundles_metadata')['LazyBundle']);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[TestWith([RequiredArgumentBundle::class])]
    #[TestWith([OptionalArgumentBundle::class])]
    public function testBundlesKeepTheirConstructorArgumentsOnWarmBoot(string $bundleClass)
    {
        $kernel = new CustomBundlesKernel('test', false, $this->varDir, [new $bundleClass('custom')]);
        $kernel->boot();
        $kernel->shutdown();

        $kernel = new CustomBundlesKernel('test', false, $this->varDir, [new $bundleClass('custom')]);
        $kernel->boot();

        $this->assertSame('custom', current($kernel->getBundles())->argument);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testBundleCacheIsRemovedWhenABundleGetsConstructorArguments()
    {
        $dir = $this->varDir.'/constructor_arguments';
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/bundles.php', '<?php return [];');
        touch($dir.'/config/bundles.php', time() - 10);
        file_put_contents($dir.'/config/services.yaml', '');

        $kernel = new CustomBundlesKernel('test', true, $dir, [new TestAbstractBundle()]);
        $kernel->boot();
        $kernel->shutdown();

        $cachePath = $kernel->getBuildDir().'/'.$kernel->getTestContainerClass().'.bundles.php';
        $this->assertFileExists($cachePath);

        touch($dir.'/config/services.yaml', time() + 10);

        $kernel = new CustomBundlesKernel('test', true, $dir, [new RequiredArgumentBundle('custom')]);
        $kernel->boot();

        $this->assertFileDoesNotExist($cachePath);
    }

    public function testRegisterBundlesCanCallGetBundlesOnReboot()
    {
        $kernel = new BundleReadingKernel('test', true, $this->varDir);
        $kernel->boot();
        $kernel->shutdown();
        $kernel->boot();

        $this->assertSame([[], []], $kernel->registeredBundles);
        $this->assertSame(['TestAbstractBundle'], array_keys($kernel->getBundles()));
    }

    public function testConfigureContainerHook()
    {
        $kernel = new ConfigureContainerKernel('test', true);
        $kernel->boot();
        $this->assertTrue($kernel->getContainer()->getParameter('configured'));
    }

    public function testDefaultContainerConfigurationLoadsServicesYaml()
    {
        $dir = $this->varDir;
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/services.yaml', "parameters:\n    from_yaml: true\n");

        $kernel = $this->createKernel();
        $kernel->boot();

        $this->assertTrue($kernel->getContainer()->getParameter('from_yaml'));
    }

    public function testAddingServicesYamlNextToServicesPhpInvalidatesTheContainer()
    {
        // a project of its own, as the freshness of a container is remembered for the whole process
        $dir = $this->varDir.'/services_yaml';
        @mkdir($dir.'/config', 0o777, true);
        file_put_contents($dir.'/config/services.php', '<?php return static function ('.ContainerConfigurator::class.' $c) { $c->parameters()->set(\'from_php\', true); };');

        $kernel = new TestKernel('test', true, $dir);
        $kernel->boot();
        $kernel->shutdown();

        file_put_contents($dir.'/config/services.yaml', "parameters:\n    added_yaml: true\n");

        $kernel = new TestKernel('test', true, $dir);
        $kernel->boot();

        $this->assertTrue($kernel->getContainer()->getParameter('added_yaml'));
    }

    public function testBundleExtensionIsRegistered()
    {
        $kernel = $this->createKernelWithBundles([new ExtensionBundle()]);
        $kernel->boot();

        $this->assertTrue($kernel->getContainer()->hasParameter('extension_bundle.loaded'));
    }

    public function testBundleExtensionIsLoadedWithoutExplicitConfig()
    {
        $kernel = $this->createKernelWithBundles([new ImplicitExtensionBundle()]);
        $kernel->boot();

        $this->assertTrue($kernel->getContainer()->hasParameter('implicit_extension.loaded'));
    }

    public function testBundleAsCompilerPass()
    {
        $kernel = $this->createKernelWithBundles([new CompilerPassBundle()]);
        $kernel->boot();

        $this->assertTrue($kernel->getContainer()->hasParameter('compiler_pass.processed'));
    }

    public function testRequiredBundleChildrenAreRegisteredBeforeParent()
    {
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [MetaParentBundle::class => ['all' => true]]);
        $kernel->boot();

        $this->assertSame(['ChildBundle', 'MetaParentBundle'], array_keys($kernel->getBundles()));
    }

    public function testRequiredBundleDeduplicatesByClass()
    {
        // ChildBundle is listed explicitly AND required by MetaParentBundle
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [
            ChildBundle::class => ['all' => true],
            MetaParentBundle::class => ['all' => true],
        ]);
        $kernel->boot();

        $this->assertSame(['ChildBundle', 'MetaParentBundle'], array_keys($kernel->getBundles()));
    }

    public function testNestedRequiredBundles()
    {
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [TopMetaBundle::class => ['all' => true]]);
        $kernel->boot();

        $this->assertSame(['LeafBundle', 'MiddleMetaBundle', 'TopMetaBundle'], array_keys($kernel->getBundles()));
    }

    public function testTwoRequiredBundlesWithSameChild()
    {
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [
            MetaParentBundle::class => ['all' => true],
            SecondMetaParentBundle::class => ['all' => true],
        ]);
        $kernel->boot();

        $this->assertSame(['ChildBundle', 'MetaParentBundle', 'SecondMetaParentBundle'], array_keys($kernel->getBundles()));
    }

    public function testRequiredBundleSelfReferenceIsDeduped()
    {
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [SelfReferencingMetaBundle::class => ['all' => true]]);
        $kernel->boot();

        $this->assertSame(['SelfReferencingMetaBundle'], array_keys($kernel->getBundles()));
    }

    public function testRequiredBundleCircularReferenceIsDeduped()
    {
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [CircularMetaBundleA::class => ['all' => true]]);
        $kernel->boot();

        // Both bundles are registered (circular reference doesn't cause infinite loop)
        $this->assertSame(['CircularMetaBundleB', 'CircularMetaBundleA'], array_keys($kernel->getBundles()));
    }

    public function testRequiredBundleIgnoreOnInvalid()
    {
        $kernel = new RequiredBundleKernel('test', true, $this->varDir, [IgnoreOnInvalidBundle::class => ['all' => true]]);
        $kernel->boot();

        $this->assertSame(['IgnoreOnInvalidBundle'], array_keys($kernel->getBundles()));
    }

    private function writeBundlesFile(array $classes): void
    {
        @mkdir($this->varDir.'/config', 0o777, true);
        $code = array_map(static fn ($class) => var_export($class, true)." => ['all' => true]", $classes);
        file_put_contents($this->varDir.'/config/bundles.php', '<?php return ['.implode(', ', $code).'];');
    }

    private function createKernel(string $env = 'test', bool $debug = true): TestKernel
    {
        return new TestKernel($env, $debug, $this->varDir);
    }

    private function createKernelWithBundles(array $bundles): BundleTestKernel
    {
        return new BundleTestKernel($bundles, $this->varDir);
    }
}

class TestKernel extends AbstractKernel
{
    use KernelTrait {
        registerBundles as public;
    }

    public function __construct(string $env, bool $debug, private string $dir = '')
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir ?: sys_get_temp_dir().'/sf_abstract_kernel_test';
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function getTestContainerClass(): string
    {
        return $this->getContainerClass();
    }

    public function getInstantiatedBundles(): array
    {
        return $this->bundles;
    }
}

class BuildHookKernel extends TestKernel
{
    protected function build(ContainerBuilder $container): void
    {
        $container->setParameter('build_hook_called', true);
    }
}

class BuildCallbackKernel extends TestKernel
{
    public function __construct(string $env, bool $debug, string $dir, private ?\Closure $buildCallback = null)
    {
        parent::__construct($env, $debug, $dir);
    }

    protected function build(ContainerBuilder $container): void
    {
        if ($this->buildCallback) {
            ($this->buildCallback)($container);
        }
    }
}

class PercentProjectDirKernel extends TestKernel
{
    protected function build(ContainerBuilder $container): void
    {
        $container->setParameter('percent.interpolated', '%kernel.project_dir%/config');
    }
}

class PublicConfigurationKernel extends AbstractKernel
{
    // registers the container configuration publicly, like HttpKernel's Kernel
    use KernelTrait {
        registerBundles as public;
        registerContainerConfiguration as public;
    }

    public function __construct(string $env, bool $debug, private string $dir)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }
}

class ParentBuildContainerKernel extends PublicConfigurationKernel
{
    // uses the trait again, like MicroKernelTrait does on top of HttpKernel's Kernel
    use KernelTrait {
        registerBundles as public;
        registerContainerConfiguration as private doRegisterContainerConfiguration;
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $this->doRegisterContainerConfiguration($loader);
    }

    public function getTestContainerBuilder(): ContainerBuilder
    {
        return $this->buildContainer();
    }

    protected function buildContainer(): ContainerBuilder
    {
        return parent::buildContainer();
    }

    private function getConfigDir(): string
    {
        return $this->getProjectDir().'/etc';
    }
}

class ConfigureContainerKernel extends TestKernel
{
    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()->set('configured', true);
    }
}

class ContainerReferencingKernel extends TestKernel
{
    protected function build(ContainerBuilder $container): void
    {
        $container->register('container_referencing', ContainerReferencingService::class)
            ->setPublic(true)
            ->addArgument(new Reference('service_container'));
    }
}

class ContainerReferencingService
{
    public static bool $destructed = false;

    public function __construct(
        private ContainerInterface $container,
    ) {
    }

    public function __destruct()
    {
        self::$destructed = true;
    }
}

class SelfReferencingKernel extends TestKernel
{
    protected function build(ContainerBuilder $container): void
    {
        $container->register('self_referencing', SelfReferencingService::class)->setPublic(true);
    }
}

class SelfReferencingService
{
    public static bool $destructed = false;

    public self $self;

    public function __construct()
    {
        $this->self = $this;
    }

    public function __destruct()
    {
        self::$destructed = true;
    }
}

class BundleTestKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(private array $testBundles, private string $dir)
    {
        parent::__construct('test', true);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    protected function initializeBundles(): void
    {
        $this->bundles = [];
        foreach ($this->testBundles as $bundle) {
            $name = $bundle->getName();
            if (isset($this->bundles[$name])) {
                throw new \LogicException(\sprintf('Trying to register two bundles with the same name "%s".', $name));
            }
            $this->bundles[$name] = $bundle;
        }
    }
}

class CustomBundlesKernel extends TestKernel
{
    public function __construct(string $env, bool $debug, string $dir, private array $customBundles)
    {
        parent::__construct($env, $debug, $dir);
    }

    public function registerBundles(): iterable
    {
        return $this->customBundles;
    }
}

class RequiredArgumentBundle extends AbstractBundle
{
    public function __construct(public readonly string $argument)
    {
    }
}

class OptionalArgumentBundle extends AbstractBundle
{
    public function __construct(public readonly string $argument = 'default')
    {
    }
}

class BundleReadingKernel extends TestKernel
{
    public array $registeredBundles = [];

    public function registerBundles(): iterable
    {
        $this->registeredBundles[] = $this->getBundles();

        yield new TestAbstractBundle();
    }
}

class TestAbstractBundle extends AbstractBundle
{
}

class LazyBundle extends AbstractBundle
{
    public function getBoundContainer(): ?ContainerInterface
    {
        return $this->container ?? null;
    }
}

class BootingBundle extends AbstractBundle
{
    public function boot(): void
    {
    }
}

class ShuttingDownBundle extends AbstractBundle
{
    public function shutdown(): void
    {
    }
}

class ContainerAwareBundle extends AbstractBundle
{
    public function setContainer(?ContainerInterface $container): void
    {
        $this->container = $container;
    }
}

class ConstructedBundle extends AbstractBundle
{
    public function __construct()
    {
    }
}

class ExtensionBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->setParameter('extension_bundle.loaded', true);
    }
}

class CompilerPassBundle extends AbstractBundle implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->setParameter('compiler_pass.processed', true);
    }
}

class ImplicitExtensionBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->setParameter('implicit_extension.loaded', true);
    }
}

class ChildBundle extends AbstractBundle
{
}

#[RequiredBundle(ChildBundle::class)]
class MetaParentBundle extends AbstractBundle
{
}

class LeafBundle extends AbstractBundle
{
}

#[RequiredBundle(LeafBundle::class)]
class MiddleMetaBundle extends AbstractBundle
{
}

#[RequiredBundle(MiddleMetaBundle::class)]
class TopMetaBundle extends AbstractBundle
{
}

#[RequiredBundle(ChildBundle::class)]
class SecondMetaParentBundle extends AbstractBundle
{
}

#[RequiredBundle('NonExistent\\Bundle\\ThatDoesNotExist', ignoreOnInvalid: true)]
class IgnoreOnInvalidBundle extends AbstractBundle
{
}

#[RequiredBundle(self::class)]
class SelfReferencingMetaBundle extends AbstractBundle
{
}

#[RequiredBundle(CircularMetaBundleB::class)]
class CircularMetaBundleA extends AbstractBundle
{
}

#[RequiredBundle(CircularMetaBundleA::class)]
class CircularMetaBundleB extends AbstractBundle
{
}

class RequiredBundleKernel extends TestKernel
{
    use KernelTrait {
        registerBundles as public;
    }

    public function __construct(string $env, bool $debug, private string $testDir, private array $bundlesDefinition)
    {
        parent::__construct($env, $debug, $testDir);
    }

    public function getProjectDir(): string
    {
        return $this->testDir;
    }

    private function getBundlesDefinition(): array
    {
        return $this->bundlesDefinition;
    }
}

interface ResettableKernelContainer extends ContainerInterface, ResetInterface
{
}

interface ShutdownAwareKernelContainer extends ContainerInterface, ShutdownInterface
{
}
