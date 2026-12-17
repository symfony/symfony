<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Compiler;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\ExtensionConfigTrees;
use Symfony\Component\DependencyInjection\Compiler\PhpConfigReferenceDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Loader\Configurator\RoutesReference;

class PhpConfigReferenceDumpPassTest extends TestCase
{
    private string $readOnlyDir;
    private string $tempDir;

    public static function setUpBeforeClass(): void
    {
        ClassExistsMock::register(PhpConfigReferenceDumpPass::class);
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/sf_dependency-injection_'.hash('xxh32', __FILE__);
        mkdir($this->tempDir, 0o777, true);

        // Create a read-only directory to simulate write errors
        $this->readOnlyDir = $this->tempDir.'/readonly';
        mkdir($this->readOnlyDir, 0o444, true);

        // Make the directory read-only on Windows
        if ('\\' === \DIRECTORY_SEPARATOR) {
            exec('attrib +r '.escapeshellarg($this->readOnlyDir));
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            if ('\\' === \DIRECTORY_SEPARATOR) {
                exec('attrib -r '.escapeshellarg($this->readOnlyDir));
            }

            $fs = new Filesystem();
            $fs->remove($this->tempDir);
        }

        ClassExistsMock::withMockedClasses([]);
    }

    public function testProcessWithConfigDir()
    {
        $container = new ContainerBuilder();
        $container->setParameter('.container.known_envs', ['test', 'dev']);

        $pass = new PhpConfigReferenceDumpPass($this->tempDir.'/reference.php', new ExtensionConfigTrees([
            TestBundle::class => ['all' => true],
        ]));
        $pass->process($container);

        $referenceFile = $this->tempDir.'/reference.php';
        $this->assertFileExists($referenceFile);

        $content = file_get_contents($referenceFile);
        $this->assertStringContainsString('namespace Symfony\Component\DependencyInjection\Loader\Configurator;', $content);
        $this->assertStringContainsString('final class App', $content);
        $this->assertStringContainsString('public static function config(array $config): array', $content);
        $this->assertEquals([new FileResource(realpath($this->tempDir).'/reference.php')], $container->getResources());
    }

    #[Group('not-root')]
    public function testProcessIgnoresFileWriteErrors()
    {
        $container = new ContainerBuilder();
        $container->setParameter('.container.known_envs', ['dev', 'prod', 'test']);

        $pass = new PhpConfigReferenceDumpPass($this->readOnlyDir.'/reference.php', new ExtensionConfigTrees([
            TestBundle::class => ['all' => true],
        ]));

        $pass->process($container);
        $this->assertFileDoesNotExist($this->readOnlyDir.'/reference.php');
        $this->assertEmpty($container->getResources());
    }

    public function testProcessGeneratesExpectedReferenceFile()
    {
        $container = new ContainerBuilder();
        $container->setParameter('.container.known_envs', ['dev', 'prod', 'test']);

        $container->registerExtension(new TestExtension(false));
        $container->registerExtension(new AppExtension());
        $container->registerExtension(new EmptyConfigExtension());
        $container->registerExtension(new PrototypedConfigExtension());

        $pass = new PhpConfigReferenceDumpPass($this->tempDir.'/reference.php', new ExtensionConfigTrees([
            TestBundle::class => ['all' => true],
            EmptyConfigBundle::class => ['all' => true],
        ]));
        $pass->process($container);

        if ($_ENV['TEST_GENERATE_FIXTURES'] ?? false) {
            copy($this->tempDir.'/reference.php', __DIR__.'/../Fixtures/reference.php');
            self::markTestIncomplete('TEST_GENERATE_FIXTURES is set');
        }

        $this->assertFileMatchesFormatFile(__DIR__.'/../Fixtures/reference.php', $this->tempDir.'/reference.php');
        $this->assertEquals([new FileResource(realpath($this->tempDir).'/reference.php')], $container->getResources());
    }

    public function testProcessWithoutRouting()
    {
        ClassExistsMock::withMockedClasses([RoutesReference::class => false]);

        $container = new ContainerBuilder();
        $container->setParameter('.container.known_envs', ['dev', 'prod', 'test']);

        $pass = new PhpConfigReferenceDumpPass($this->tempDir.'/reference.php', new ExtensionConfigTrees([
            TestBundle::class => ['all' => true],
        ]));
        $pass->process($container);

        $content = file_get_contents($this->tempDir.'/reference.php');
        $this->assertStringContainsString('final class App', $content);
        $this->assertStringNotContainsString('namespace Symfony\\Component\\Routing', $content);
        $this->assertStringNotContainsString('final class Routes', $content);
    }

    #[TestWith([self::class])]
    #[TestWith(['Symfony\\NotARealClass'])]
    public function testProcessWithInvalidBundleClass(string $invalidClass)
    {
        $container = new ContainerBuilder();
        $container->setParameter('.container.known_envs', ['test', 'dev']);

        $pass = new PhpConfigReferenceDumpPass($this->tempDir.'/reference.php', new ExtensionConfigTrees([
            $invalidClass => ['dev' => true],
        ]));
        $pass->process($container);

        $referenceFile = $this->tempDir.'/reference.php';
        $this->assertFileExists($referenceFile);
    }
}

class TestBundle extends AbstractBundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        return new TestExtension(true);
    }
}

class TestExtension extends Extension
{
    public function __construct(private readonly bool $fromBundle)
    {
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getNamespace(): string
    {
        return 'test';
    }

    public function getXsdValidationBasePath(): string
    {
        return '';
    }

    public function getAlias(): string
    {
        return 'test';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new TestConfiguration($this->fromBundle);
    }
}

class TestConfiguration implements ConfigurationInterface
{
    public function __construct(private readonly bool $fromBundle)
    {
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('test');
        $rootNode = $treeBuilder->getRootNode();

        if ($rootNode instanceof ArrayNodeDefinition) {
            $rootNode
                ->children()
                    ->scalarNode('enabled')->defaultFalse()->end()
                    ->arrayNode('options')
                        ->children()
                            ->scalarNode('name')->end()
                            ->integerNode('count')->end()
                        ->end()
                    ->end()
                    ->booleanNode('fromBundle')->defaultValue($this->fromBundle)->end()
                    ->variableNode('app_alias')->aliasOf('app')->setDeprecated('symfony/test', '1.0')->end()
                    ->variableNode('unknown_alias')->aliasOf('unknown')->end()
                ->end();
        }

        return $treeBuilder;
    }
}

class AppExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new AppConfiguration();
    }
}

class AppConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        return new TreeBuilder('app', 'boolean');
    }
}

class EmptyConfigBundle extends AbstractBundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        return new EmptyConfigExtension();
    }
}

class EmptyConfigExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new EmptyConfiguration();
    }
}

class EmptyConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        return new TreeBuilder('empty_config');
    }
}

class PrototypedConfigExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new PrototypedConfiguration();
    }
}

class PrototypedConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('prototyped_config');
        $rootNode = $treeBuilder->getRootNode();

        if ($rootNode instanceof ArrayNodeDefinition) {
            $rootNode
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('value')->end()
                    ->end()
                ->end();
        }

        return $treeBuilder;
    }
}
