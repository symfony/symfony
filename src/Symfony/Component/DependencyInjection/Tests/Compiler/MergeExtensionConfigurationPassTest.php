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
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationContainerBuilder;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\UndefinedExtensionHandler;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;

class MergeExtensionConfigurationPassTest extends TestCase
{
    public function testExtensionLogsArePreservedDuringCompilation()
    {
        $extension = new LoggingExtension();
        $container = new ContainerBuilder();
        $container->registerExtension($extension);
        $container->loadFromExtension('logging');
        $container->compile();

        $this->assertSame([
            LoggingExtension::class.': Prepending configuration',
            LoggingExtension::class.': Loading services'."\n".LoggingExtension::class.': Configuring aliases',
            LoggingExtension::class.': Using %env(DI_EXTENSION_LOG_TEST)%',
        ], array_values(array_filter($container->getCompiler()->getLog(), static fn (string $message) => str_starts_with($message, LoggingExtension::class.': '))));
    }

    public function testExpressionLanguageProviderForwarding()
    {
        $tmpProviders = [];

        $extension = $this->createMock(ExtensionInterface::class);
        $extension
            ->method('getAlias')
            ->willReturn('foo');
        $extension->expects($this->once())
            ->method('load')
            ->willReturnCallback(static function (array $config, ContainerBuilder $container) use (&$tmpProviders) {
                $tmpProviders = $container->getExpressionLanguageProviders();
            });

        $provider = $this->createStub(ExpressionFunctionProviderInterface::class);
        $container = new ContainerBuilder(new ParameterBag());
        $container->registerExtension($extension);
        $container->prependExtensionConfig('foo', ['bar' => true]);
        $container->addExpressionLanguageProvider($provider);

        $pass = new MergeExtensionConfigurationPass();
        $pass->process($container);

        $this->assertEquals([$provider], $tmpProviders);
    }

    public function testExtensionLoadGetAMergeExtensionConfigurationContainerBuilderInstance()
    {
        $extension = $this->getMockBuilder(FooExtension::class)->onlyMethods(['load'])->getMock();
        $extension->expects($this->once())
            ->method('load')
            ->with($this->isArray(), $this->isInstanceOf(MergeExtensionConfigurationContainerBuilder::class))
        ;

        $container = new ContainerBuilder(new ParameterBag());
        $container->registerExtension($extension);
        $container->prependExtensionConfig('foo', []);

        $pass = new MergeExtensionConfigurationPass();
        $pass->process($container);
    }

    public function testExtensionConfigurationIsTrackedByDefault()
    {
        $extension = $this->getMockBuilder(FooExtension::class)->onlyMethods(['getConfiguration'])->getMock();
        $extension->expects($this->exactly(3))
            ->method('getConfiguration')
            ->willReturn(new FooConfiguration());

        $container = new ContainerBuilder(new ParameterBag());
        $container->registerExtension($extension);
        $container->prependExtensionConfig('foo', ['bar' => true]);

        $pass = new MergeExtensionConfigurationPass();
        $pass->process($container);

        $this->assertContainsEquals(new FileResource(__FILE__), $container->getResources());
    }

    public function testOverriddenEnvsAreMerged()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->prependExtensionConfig('foo', ['bar' => '%env(FOO)%']);
        $container->prependExtensionConfig('foo', ['bar' => '%env(BAR)%', 'baz' => '%env(BAZ)%']);

        $pass = new MergeExtensionConfigurationPass();
        $pass->process($container);

        $this->assertSame(['BAZ', 'FOO'], array_keys($container->getParameterBag()->getEnvPlaceholders()));
        $this->assertSame(['BAZ' => 1, 'FOO' => 0], $container->getEnvCounters());
    }

    public function testEnvOfExtensionDefinitionReplacedByUserDefinitionIsCounted()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->prependExtensionConfig('foo', ['bar' => '%env(FOO)%']);
        $container->register('foo.bar', \ArrayObject::class);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(\ArrayObject::class, $container->getDefinition('foo.bar')->getClass());
        $this->assertSame(['FOO' => 1], $container->getEnvCounters());
    }

    public function testEnvOfExtensionDefinitionReplacedByUserAliasIsCounted()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->prependExtensionConfig('foo', ['bar' => '%env(FOO)%']);
        $container->register('mock', \ArrayObject::class);
        $container->setAlias('foo.bar', 'mock');

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertFalse($container->hasDefinition('foo.bar'));
        $this->assertSame(['FOO' => 1], $container->getEnvCounters());
    }

    public function testUnserializableExtensionDefinitionReplacedByUserDefinition()
    {
        $extension = $this->createStub(ExtensionInterface::class);
        $extension->method('getAlias')->willReturn('closure_argument');
        $extension->method('load')->willReturnCallback(static function (array $configs, ContainerBuilder $container) {
            $container->register('closure_argument', \stdClass::class)->setArguments([static fn () => null]);
        });

        $container = new ContainerBuilder();
        $container->registerExtension($extension);
        $container->prependExtensionConfig('closure_argument', []);
        $container->register('closure_argument', \ArrayObject::class);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(\ArrayObject::class, $container->getDefinition('closure_argument')->getClass());
    }

    public function testEnvOverriddenInPreviousExtensionIsTrackedWhenReused()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->registerExtension(new TestCccExtension());
        $container->prependExtensionConfig('foo', ['bool_node' => false]);
        $container->prependExtensionConfig('foo', ['bool_node' => '%env(bool:FOO)%']);
        $container->prependExtensionConfig('test_ccc', ['bool_node' => '%env(bool:FOO)%']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(['bool:FOO'], array_keys($container->getParameterBag()->getEnvPlaceholders()));
    }

    public function testEnvOverriddenInPreviousExtensionIsTrackedWhenReusedWithoutProcessConfiguration()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->registerExtension(new RawConfigExtension());
        $container->prependExtensionConfig('foo', ['bool_node' => false]);
        $container->prependExtensionConfig('foo', ['bool_node' => '%env(bool:FOO)%']);
        $container->prependExtensionConfig('raw_config', ['bool_node' => '%env(bool:FOO)%']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(['bool:FOO'], array_keys($container->getParameterBag()->getEnvPlaceholders()));
    }

    public function testProcessedEnvsAreIncompatibleWithResolve()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Using a cast in "env(int:FOO)" is incompatible with resolution at compile time in "Symfony\Component\DependencyInjection\Tests\Compiler\BarExtension". The logic in the extension should be moved to a compiler pass, or an env parameter with no cast should be used instead.');
        $container = new ContainerBuilder();
        $container->registerExtension(new BarExtension());
        $container->prependExtensionConfig('bar', []);

        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testThrowingExtensionsGetMergedBag()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new ThrowingExtension());
        $container->prependExtensionConfig('throwing', ['bar' => '%env(FOO)%']);

        try {
            $pass = new MergeExtensionConfigurationPass();
            $pass->process($container);
            $this->fail('An exception should have been thrown.');
        } catch (\Exception $e) {
            $this->assertSame('here', $e->getMessage());
        }

        $this->assertSame(['FOO'], array_keys($container->getParameterBag()->getEnvPlaceholders()));
    }

    public function testMissingParameterIncludesExtension()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->prependExtensionConfig('foo', [
            'foo' => '%missing_parameter%',
        ]);

        $pass = new MergeExtensionConfigurationPass();
        try {
            $pass = new MergeExtensionConfigurationPass();
            $pass->process($container);
            $this->fail('An exception should have been thrown.');
        } catch (\Exception $e) {
            $this->assertInstanceOf(ParameterNotFoundException::class, $e);
            $this->assertSame('You have requested a non-existent parameter "missing_parameter" while loading extension "foo".', $e->getMessage());
        }
    }

    public function testReuseEnvPlaceholderGeneratedByPreviousExtension()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->registerExtension(new TestCccExtension());
        $container->prependExtensionConfig('foo', ['bool_node' => '%env(bool:MY_ENV_VAR)%']);
        $container->prependExtensionConfig('test_ccc', ['bool_node' => '%env(bool:MY_ENV_VAR)%']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->addToAssertionCount(1);
    }

    public function testExtensionAliasesAreForwardedToTheAliasedExtension()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['own' => 'first', 'target' => ['value' => 'forwarded first']]);
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'forwarded second']]);
        $container->loadFromExtension('target', ['value' => 'explicit']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['own' => 'first'], []], $container->getParameter('aliasing.configs'));
        $this->assertSame([['value' => 'forwarded first'], ['value' => 'forwarded second'], ['value' => 'explicit']], $container->getParameter('target.configs'));
        $this->assertSame([['own' => 'first'], []], $container->getExtensionConfig('aliasing'));
    }

    public function testExtensionAliasesAreMergedInLoadOrder()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('target', ['value' => 'first']);
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'second'], 'shorthand' => 'third']);
        $container->loadFromExtension('target', ['value' => 'fourth']);
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'fifth']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'first'], ['value' => 'second'], ['value' => 'third'], ['value' => 'fourth'], ['value' => 'fifth']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesKeepPrependedConfigsFirst()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('target', ['value' => 'loaded first']);
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'loaded second']]);
        $container->prependExtensionConfig('aliasing', ['target' => ['value' => 'prepended first']]);
        $container->prependExtensionConfig('target', ['value' => 'prepended second']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'prepended second'], ['value' => 'prepended first'], ['value' => 'loaded first'], ['value' => 'loaded second']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesKeepPrependedValuesThatAreNotArraysFirst()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'loaded']]);

        $instanceof = [];
        $configurator = new ContainerConfigurator($container, new PhpFileLoader($container, new FileLocator()), $instanceof, __FILE__, __FILE__);
        $configurator->extension('target', 'prepended with the DSL', true);

        $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__).'/Fixtures/yaml'), prepend: true);
        $loader->load('scalar_target_config.yml');

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(['prepended from a file', 'prepended with the DSL', ['value' => 'loaded']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesKeepTheLoadOrderOfMergedConfigs()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'first']]);

        $other = new ContainerBuilder();
        $other->prependExtensionConfig('target', ['value' => 'merged']);
        $container->merge($other);

        $container->loadFromExtension('aliasing', ['target' => ['value' => 'last']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'first'], ['value' => 'merged'], ['value' => 'last']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesAreForwardedWhenTheExtensionIsItsOwnConfiguration()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new SelfConfiguringAliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('self_configuring_aliasing', ['target' => ['value' => 'forwarded']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'forwarded']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesNormalizeTheirValueBeforeForwarding()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['target' => null]);
        $container->loadFromExtension('aliasing', ['target' => false]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([[], ['enabled' => false]], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesResolveParametersBeforeNormalizing()
    {
        $container = new ContainerBuilder();
        $container->setParameter('some_bool', false);
        $container->setParameter('some_config', ['value' => 'from parameter']);
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['target' => '%some_bool%']);
        $container->loadFromExtension('aliasing', ['target' => '%some_config%']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['enabled' => false], ['value' => 'from parameter']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesDoNotTrackOverriddenEnvs()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new FooExtension());
        $container->loadFromExtension('aliasing', ['foo' => ['bar' => '%env(BAR)%', 'baz' => '%env(BAZ)%']]);
        $container->loadFromExtension('aliasing', ['foo' => ['bar' => '%env(FOO)%']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(['BAZ', 'FOO'], array_keys($container->getParameterBag()->getEnvPlaceholders()));
        $this->assertSame(['BAZ' => 1, 'FOO' => 0], $container->getEnvCounters());
    }

    public function testExtensionAliasesReportTheSourceOfAnUnknownParameter()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['target' => '%not_a_parameter%']);

        try {
            (new MergeExtensionConfigurationPass())->process($container);
            $this->fail('->process() should throw when an aliased value references an unknown parameter');
        } catch (ParameterNotFoundException $e) {
            $this->assertStringContainsString('aliasing', $e->getMessage());
        }
    }

    public function testExtensionAliasesCanWrapAScalarShorthand()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['shorthand' => 'redis://localhost']);
        $container->loadFromExtension('aliasing', ['shorthand' => ['value' => 'explicit']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'redis://localhost'], ['value' => 'explicit']], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesAcceptTheHyphenatedSpellingOfTheirKey()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['under-scored' => ['value' => 'hyphenated']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'hyphenated']], $container->getParameter('target.configs'));
        $this->assertSame([[]], $container->getExtensionConfig('aliasing'));
    }

    public function testExtensionAliasesUseTheXmlRemappingOfTheirParent()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['item' => ['value' => 'single']]);
        $container->loadFromExtension('aliasing', ['item' => [['value' => 'first'], ['value' => 'second']]]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([[['value' => 'single']], [['value' => 'first'], ['value' => 'second']]], $container->getParameter('target.configs'));
    }

    public function testExtensionAliasesRejectValuesThatAreNotArrays()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['target' => 'not an array']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "aliasing.target" configuration must be an array or null, "string" given.');

        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testExtensionAliasesRequireTheAliasedExtension()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->loadFromExtension('aliasing', ['target' => []]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "aliasing.target" configuration is handled by the "target" extension, which is not registered.');

        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testExtensionAliasesIgnoreDisabledSectionsOfAnUnregisteredExtension()
    {
        $container = new ContainerBuilder();
        $container->setParameter('some_bool', false);
        $container->registerExtension(new AliasingExtension());
        $container->loadFromExtension('aliasing', ['own' => 'first', 'target' => false]);
        $container->loadFromExtension('aliasing', ['target' => ['enabled' => false, 'value' => 'ignored']]);
        $container->loadFromExtension('aliasing', ['target' => '%some_bool%']);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['own' => 'first'], [], []], $container->getParameter('aliasing.configs'));
    }

    public function testExtensionAliasesOfAnUnregisteredExtensionCanBeDisabledByALaterConfig()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'first']]);
        $container->loadFromExtension('aliasing', ['target' => false]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([[], []], $container->getParameter('aliasing.configs'));
    }

    public function testExtensionAliasesOfAnUnregisteredExtensionCanBeEnabledByALaterConfig()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->loadFromExtension('aliasing', ['target' => false]);
        $container->loadFromExtension('aliasing', ['target' => ['value' => 'last']]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "aliasing.target" configuration is handled by the "target" extension, which is not registered.');

        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testAnUnregisteredExtensionOwnedByAComponentNamesThePackageToInstall()
    {
        $container = new ContainerBuilder();
        UndefinedExtensionHandler::addPackages($container, ['notifier' => 'symfony/notifier']);
        $container->registerExtension(new AliasingExtension());
        $container->loadFromExtension('aliasing', ['notifier' => []]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "aliasing.notifier" configuration is handled by the "notifier" extension, which is not registered. Try running "composer require symfony/notifier".');

        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testRootScalarConfigIsWrappedByTheConfigurationTree()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new ShorthandExtension());
        $container->setExtensionConfig('shorthand', ['redis://localhost', ['value' => 'explicit']]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(['value' => 'explicit'], $container->getParameter('shorthand.config'));
        $this->assertSame(['redis://localhost', ['value' => 'explicit']], $container->getParameter('shorthand.configs'));
    }

    public function testRootScalarConfigIsRejectedWhenTheConfigurationTreeExpectsAnArray()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FooExtension());
        $container->setExtensionConfig('foo', ['not an array']);

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage('Invalid type for path "foo". Expected "array", but got "string"');

        (new MergeExtensionConfigurationPass())->process($container);
    }

    public function testExtensionAliasesLeaveRootValuesThatAreNotArraysAlone()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->setExtensionConfig('aliasing', ['not an array', ['target' => ['value' => 'forwarded']]]);

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame(['not an array', []], $container->getParameter('aliasing.configs'));
        $this->assertSame([['value' => 'forwarded']], $container->getParameter('target.configs'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDeprecatedExtensionAliasesTriggerTheirDeprecation()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AliasingExtension());
        $container->registerExtension(new TargetExtension());
        $container->loadFromExtension('aliasing', ['legacy' => ['value' => 'legacy']]);

        $this->expectUserDeprecationMessage('Since symfony/test 1.0: The "aliasing.legacy" configuration is deprecated, use "target" instead.');

        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertSame([['value' => 'legacy']], $container->getParameter('target.configs'));
    }
}

class FooConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('foo');
        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('bar')->end()
                ->scalarNode('baz')->end()
                ->booleanNode('bool_node')->end()
            ->end();

        return $treeBuilder;
    }
}

class FooExtension extends Extension
{
    public function getAlias(): string
    {
        return 'foo';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return new FooConfiguration();
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = $this->getConfiguration($configs, $container);
        $config = $this->processConfiguration($configuration, $configs);

        if (isset($config['baz'])) {
            $container->getParameterBag()->get('env(BOZ)');
            $container->resolveEnvPlaceholders($config['baz']);
        }

        if (isset($config['bar'])) {
            $container->register('foo.bar', \stdClass::class)->setArguments([$config['bar']]);
        }

        $container->setParameter('foo.param', 'ccc');
    }
}

class BarExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->resolveEnvPlaceholders('%env(int:FOO)%', true);
    }
}

class ThrowingExtension extends Extension
{
    public function getAlias(): string
    {
        return 'throwing';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return new FooConfiguration();
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        throw new \Exception('here');
    }
}

final class TestCccConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('test_ccc');
        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('bool_node')->end()
            ->end();

        return $treeBuilder;
    }
}

final class TestCccExtension extends Extension
{
    public function getAlias(): string
    {
        return 'test_ccc';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return new TestCccConfiguration();
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = $this->getConfiguration($configs, $container);
        $this->processConfiguration($configuration, $configs);
    }
}

final class ShorthandConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('shorthand');
        $treeBuilder->getRootNode()
            ->acceptAndWrap(['string'], 'value')
            ->children()
                ->scalarNode('value')->end()
            ->end();

        return $treeBuilder;
    }
}

final class ShorthandExtension extends Extension
{
    public function getAlias(): string
    {
        return 'shorthand';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return new ShorthandConfiguration();
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->setParameter('shorthand.configs', $configs);
        $container->setParameter('shorthand.config', $this->processConfiguration(new ShorthandConfiguration(), $configs));
    }
}

final class AliasingConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('aliasing');
        $treeBuilder->getRootNode()
            ->fixXmlConfig('item')
            ->children()
                ->scalarNode('own')->end()
                ->variableNode('target')->attribute('alias_of', 'target')->treatFalseLike(['enabled' => false])->end()
                ->variableNode('items')->attribute('alias_of', 'target')->end()
                ->variableNode('under_scored')->attribute('alias_of', 'target')->end()
                ->variableNode('shorthand')->attribute('alias_of', 'target')->beforeNormalization()->ifString()->then(static fn ($v) => ['value' => $v])->end()->end()
                ->variableNode('legacy')->attribute('alias_of', 'target')->setDeprecated('symfony/test', '1.0', 'The "%path%" configuration is deprecated, use "target" instead.')->end()
                ->variableNode('notifier')->attribute('alias_of', 'notifier')->end()
                ->variableNode('foo')->attribute('alias_of', 'foo')->end()
            ->end();

        return $treeBuilder;
    }
}

final class AliasingExtension extends Extension
{
    public function getAlias(): string
    {
        return 'aliasing';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return new AliasingConfiguration();
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->setParameter('aliasing.configs', $configs);
    }
}

final class SelfConfiguringAliasingExtension extends Extension implements ConfigurationInterface
{
    public function getAlias(): string
    {
        return 'self_configuring_aliasing';
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('self_configuring_aliasing');
        $treeBuilder->getRootNode()
            ->children()
                ->variableNode('target')->attribute('alias_of', 'target')->end()
            ->end();

        return $treeBuilder;
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
    }
}

final class TargetExtension extends Extension
{
    public function getAlias(): string
    {
        return 'target';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->setParameter('target.configs', $configs);
    }
}

final class RawConfigExtension extends Extension
{
    public function getAlias(): string
    {
        return 'raw_config';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->setParameter('raw_config.bool_node', $configs[0]['bool_node']);
    }
}

final class LoggingExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        $container->log($this, 'Prepending configuration');
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->log($this, "Loading services\nConfiguring aliases");
        $container->log($this, 'Using '.$container->getParameter('env(DI_EXTENSION_LOG_TEST)'));
    }
}
