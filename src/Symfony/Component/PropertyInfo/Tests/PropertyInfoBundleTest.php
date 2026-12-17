<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests;

use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PropertyInfo\PropertyInfoBundle;
use Symfony\Component\PropertyInfo\PropertyInfoCacheExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyListExtractorInterface;
use Symfony\Component\PropertyInfo\Tests\Fixtures\TypeAliasDummy;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeInfoBundle;

class PropertyInfoBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/sf_property_info_bundle_test';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testTheExtractorIsRegisteredWithoutAnyCachePool()
    {
        $kernel = new TestPropertyInfoKernel('test', false, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertFalse($container->has('cache.property_info'));

        $propertyInfo = $container->get('test.property_info');
        $this->assertInstanceOf(PropertyInfoExtractor::class, $propertyInfo);
        $this->assertEquals(Type::string(), $propertyInfo->getType(PropertyInfoBundleSubject::class, 'foo'));
    }

    public function testTheCachePoolIsRegisteredAlongsideTheSystemPool()
    {
        $kernel = new TestPropertyInfoKernel('cached', false, $this->varDir, true);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertTrue($container->has('test.cache'));

        $propertyInfo = $container->get('test.property_info');
        $this->assertInstanceOf(PropertyInfoCacheExtractor::class, $propertyInfo);
        $this->assertEquals(Type::string(), $propertyInfo->getType(PropertyInfoBundleSubject::class, 'foo'));
    }

    public function testThePropertyInfoOfTheGivenClassesIsReadFromTheBuild()
    {
        $kernel = new TestPropertyInfoKernel('cached', false, $this->varDir, true);
        $kernel->boot();
        $container = $kernel->getContainer();

        $container->get('test.cache_warmer')->warmUp($kernel->getCacheDir(), $kernel->getBuildDir());
        $this->assertFileExists($kernel->getBuildDir().'/property_info.php');

        $propertyInfo = $container->get('test.property_info');
        $this->assertEquals(Type::string(), $propertyInfo->getType(PropertyInfoBundleSubject::class, 'foo'));
        $this->assertSame([], $container->get('test.cache')->getValues());
    }

    public function testTaggedClassProviderWarmsAdditionalClasses()
    {
        $kernel = new TestPropertyInfoKernel('cached', false, $this->varDir, true);
        $kernel->boot();
        $container = $kernel->getContainer();

        $container->get('test.cache_warmer')->warmUp($kernel->getCacheDir(), $kernel->getBuildDir());

        $propertyInfo = $container->get('test.property_info');
        $this->assertSame(['bar'], $propertyInfo->getProperties(PropertyInfoWarmupSubject::class));
        $this->assertEquals(Type::string(), $propertyInfo->getType(PropertyInfoWarmupSubject::class, 'bar'));
        $this->assertSame([], $container->get('test.cache')->getValues());
    }

    public function testTaggedExtractorsAreCollectedThroughAutoconfiguration()
    {
        $kernel = new TestPropertyInfoKernel('test', false, $this->varDir);
        $kernel->boot();

        $this->assertSame(['foo', 'bar'], $kernel->getContainer()->get('test.property_info')->getProperties(PropertyInfoBundleSubject::class));
    }

    public function testTheTypeAliasesOfTypeInfoAreResolved()
    {
        if (!class_exists(TypeInfoBundle::class)) {
            $this->markTestSkipped('symfony/type-info 8.2 or higher is required for this test.');
        }

        if (!ContainerBuilder::willBeAvailable('phpstan/phpdoc-parser', PhpDocParser::class, ['symfony/framework-bundle', 'symfony/type-info'])) {
            $this->markTestSkipped('TypeInfoBundle ignores the type aliases when "phpstan/phpdoc-parser" is only a dev dependency of the root package.');
        }

        $kernel = new TestPropertyInfoKernel('type_info', false, $this->varDir, false, ['Email' => 'non-empty-string']);
        $kernel->boot();
        $propertyInfo = $kernel->getContainer()->get('test.property_info');

        $this->assertEquals(Type::string(), $propertyInfo->getType(TypeAliasDummy::class, 'email'));
        $this->assertEquals(Type::list(Type::string()), $propertyInfo->getType(TypeAliasDummy::class, 'emails'));
    }

    public function testNothingIsRegisteredWhenDisabled()
    {
        $container = new ContainerBuilder();
        new PropertyInfoBundle()->getContainerExtension()->load([['enabled' => false]], $container);

        $this->assertFalse($container->hasDefinition('property_info'));
        $this->assertFalse($container->hasDefinition('property_info.reflection_extractor'));
        $this->assertFalse($container->hasDefinition('cache.property_info'));
    }
}

class PropertyInfoBundleSubject
{
    public string $foo = 'bar';
}

class PropertyInfoBundleListExtractor implements PropertyListExtractorInterface
{
    public function getProperties(string $class, array $context = []): ?array
    {
        return PropertyInfoBundleSubject::class === $class ? ['foo', 'bar'] : null;
    }
}

class PropertyInfoWarmupSubject
{
    public string $bar;
}

class PropertyInfoWarmupProvider implements \IteratorAggregate
{
    public function getIterator(): \Traversable
    {
        yield PropertyInfoWarmupSubject::class;
    }
}

class TestPropertyInfoKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private readonly string $dir, private readonly bool $withCacheSystem = false, private readonly ?array $typeInfoAliases = null)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new PropertyInfoBundle();

        if (null !== $this->typeInfoAliases) {
            yield new TypeInfoBundle();
        }
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        if (null !== $this->typeInfoAliases) {
            $container->extension('type_info', ['aliases' => $this->typeInfoAliases]);
        }

        $services = $container->services();
        $services
            ->set(PropertyInfoBundleListExtractor::class)->autoconfigure()
            ->alias('test.property_info', 'property_info')->public()
        ;

        if ($this->withCacheSystem) {
            $services
                ->set('cache.system', ArrayAdapter::class)
                ->set(PropertyInfoWarmupProvider::class)->tag('property_info.warmup_class_provider')
                ->alias('test.cache', 'cache.property_info')->public()
                ->alias('test.cache_warmer', 'property_info.cache_warmer')->public()
            ;
        }
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->hasDefinition('property_info.cache_warmer')) {
                    $container->getDefinition('property_info.cache_warmer')->replaceArgument(1, [PropertyInfoBundleSubject::class]);
                }
            }
        });
    }
}
