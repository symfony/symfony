<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\YamlDumper;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooClassWithDefaultArrayAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooClassWithDefaultEnumAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooClassWithDefaultObjectAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooClassWithEnumAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooUnitEnum;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooWithAbstractArgument;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Yaml;

class YamlDumperTest extends TestCase
{
    protected static string $fixturesPath;

    public static function setUpBeforeClass(): void
    {
        self::$fixturesPath = realpath(__DIR__.'/../Fixtures');
    }

    public function testDump()
    {
        $dumper = new YamlDumper(new ContainerBuilder());

        $this->assertStringEqualsGeneratedFile('services1.yml', $dumper->dump(), '->dump() dumps an empty container as an empty YAML file');
    }

    public function testAddParameters()
    {
        $container = include self::$fixturesPath.'/containers/container8.php';
        $dumper = new YamlDumper($container);
        $this->assertEqualYamlStructure(file_get_contents(self::$fixturesPath.'/yaml/services8.yml'), $dumper->dump(), '->dump() dumps parameters');
    }

    public function testAddService()
    {
        $container = include self::$fixturesPath.'/containers/container9.php';
        $dumper = new YamlDumper($container);
        $this->assertEqualYamlStructure(str_replace('%path%', self::$fixturesPath.\DIRECTORY_SEPARATOR.'includes'.\DIRECTORY_SEPARATOR, file_get_contents(self::$fixturesPath.'/yaml/services9.yml')), $dumper->dump(), '->dump() dumps services');

        $dumper = new YamlDumper($container = new ContainerBuilder());
        $container->register('foo', 'FooClass')->addArgument(new \stdClass())->setPublic(true);
        try {
            $dumper->dump();
            $this->fail('->dump() throws a RuntimeException if the container to be dumped has reference to objects or resources');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e, '->dump() throws a RuntimeException if the container to be dumped has reference to objects or resources');
            $this->assertEquals('Unable to dump a service container if a parameter is an object or a resource, got "stdClass".', $e->getMessage(), '->dump() throws a RuntimeException if the container to be dumped has reference to objects or resources');
        }
    }

    public function testDumpAutowireData()
    {
        $container = include self::$fixturesPath.'/containers/container24.php';
        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services24.yml', $dumper->dump());
    }

    public function testDumpDecoratedServices()
    {
        $container = include self::$fixturesPath.'/containers/container34.php';
        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services34.yml', $dumper->dump());
    }

    public function testDumpLoad()
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load('services_dump_load.yml');

        $this->assertEquals([new Reference('bar', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE)], $container->getDefinition('foo')->getArguments());

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_dump_load.yml', $dumper->dump());
    }

    #[TestWith(['services_dump_load_at_strings.yml'])]
    #[TestWith(['services_dump_load_deprecated_alias.yml'])]
    public function testDumpIsEqualToTheLoadedFile(string $file)
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load($file);

        $this->assertStringEqualsGeneratedFile($file, (new YamlDumper($container))->dump());
    }

    public function testInlineServices()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'Class1')
            ->setPublic(true)
            ->addArgument((new Definition('Class2'))
                ->addArgument(new Definition('Class2'))
            )
        ;

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_inline.yml', $dumper->dump());
    }

    public function testInlineServicesInCallables()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'Class1')
            ->setFactory([(new Definition('Class2'))->addArgument('bar'), 'create'])
            ->setConfigurator([new Definition('Class3'), 'configure'])
        ;

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_inline_callables.yml', $dumper->dump());
    }

    public function testTaggedArguments()
    {
        $taggedIterator = new TaggedIteratorArgument('foo', null, false, ['baz']);
        $taggedIterator2 = new TaggedIteratorArgument('foo', null, false, ['baz', 'qux'], false);
        $taggedIterator3 = new TaggedIteratorArgument('foo', null, false, [], false);

        $container = new ContainerBuilder();

        $container->register('foo_service', 'Foo')->addTag('foo');
        $container->register('baz_service', 'Baz')->addTag('foo');
        $container->register('qux_service', 'Qux')->addTag('foo');

        $container->register('foo_service_tagged_iterator', 'Bar')->addArgument($taggedIterator);
        $container->register('foo2_service_tagged_iterator', 'Bar')->addArgument($taggedIterator2);
        $container->register('foo3_service_tagged_iterator', 'Bar')->addArgument($taggedIterator3);

        $container->register('foo_service_tagged_locator', 'Bar')->addArgument(new ServiceLocatorArgument($taggedIterator));
        $container->register('foo2_service_tagged_locator', 'Bar')->addArgument(new ServiceLocatorArgument($taggedIterator2));
        $container->register('bar_service_tagged_locator', 'Bar')->addArgument(new ServiceLocatorArgument(new TaggedIteratorArgument('foo')));

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_with_tagged_argument.yml', $dumper->dump());
    }

    public function testTaggedClassMapArguments()
    {
        $container = new ContainerBuilder();

        $container->register('foo_service_tagged_class_map', 'Bar')->addArgument(new TaggedClassMapArgument('foo'));
        $container->register('foo2_service_tagged_class_map', 'Bar')->addArgument(new TaggedClassMapArgument('foo', 'key', ['Baz']));
        $container->register('foo3_service_tagged_class_map', 'Bar')->addArgument(new TaggedClassMapArgument('foo', null, ['Baz', 'Qux']));

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_with_tagged_class_map_argument.yml', $dumper->dump());
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testDeprecatedTaggedArguments()
    {
        $taggedIterator = new TaggedIteratorArgument('foo', 'barfoo', 'foobar', false, 'getPriority');
        $taggedIterator2 = new TaggedIteratorArgument('foo', null, 'foobar', false, 'getPriority');

        $container = new ContainerBuilder();

        $container->register('foo_service', 'Foo')->addTag('foo');
        $container->register('baz_service', 'Baz')->addTag('foo');
        $container->register('qux_service', 'Qux')->addTag('foo');

        $container->register('foo_service_tagged_iterator', 'Bar')->addArgument($taggedIterator);
        $container->register('foo2_service_tagged_iterator', 'Bar')->addArgument($taggedIterator2);

        $container->register('foo_service_tagged_locator', 'Bar')->addArgument(new ServiceLocatorArgument($taggedIterator));

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_with_deprecated_tagged_argument.yml', $dumper->dump());
    }

    public function testTaggedArgumentsOmitsAutoDerivedDefaultMethods()
    {
        $container = new ContainerBuilder();
        $container->register('foo_service', 'Foo')->addTag('foo');
        $container->register('with_index', 'Bar')->addArgument(new TaggedIteratorArgument('foo', 'barfoo'));

        $dumper = new YamlDumper($container);
        $yaml = $dumper->dump();

        $this->assertStringNotContainsString('default_index_method', $yaml);
        $this->assertStringNotContainsString('default_priority_method', $yaml);
        $this->assertStringContainsString('index_by: barfoo', $yaml);
    }

    public function testServiceClosure()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'Foo')
            ->addArgument(new ServiceClosureArgument(new Reference('bar', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)))
        ;

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_with_service_closure.yml', $dumper->dump());
    }

    public function testDumpLoadLazyProxyArgument()
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load('services_with_lazy_proxy_argument.yml');

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_dump_load_lazy_proxy.yml', $dumper->dump());

        $reloadedContainer = new ContainerBuilder();
        $loader = new YamlFileLoader($reloadedContainer, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load('services_dump_load_lazy_proxy.yml');

        $this->assertEquals(
            $container->getDefinition('bar_service')->getArguments(),
            $reloadedContainer->getDefinition('bar_service')->getArguments(),
        );
    }

    public function testEnvClosure()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'Foo')
            ->addArgument(new EnvClosureArgument('%env(FOO)%'))
            ->addArgument(new EnvClosureArgument('%env(FOO)%', null, true))
            ->addArgument(new EnvClosureArgument('%env(BAR)%', 'def', true))
            ->addArgument(new EnvClosureArgument('%env(FOO)%', 42))
        ;

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_with_env_closure.yml', $dumper->dump());
    }

    public function testDumpHandlesEnumeration()
    {
        $container = new ContainerBuilder();
        $container
            ->register(FooClassWithEnumAttribute::class, FooClassWithEnumAttribute::class)
            ->setPublic(true)
            ->addArgument(FooUnitEnum::BAR);

        $container->setParameter('unit_enum', FooUnitEnum::BAR);
        $container->setParameter('enum_array', [FooUnitEnum::BAR, FooUnitEnum::FOO]);

        $container->compile();
        $dumper = new YamlDumper($container);

        if (str_starts_with(Yaml::dump(FooUnitEnum::BAR), '!php/enum')) {
            $this->assertStringEqualsGeneratedFile('services_with_enumeration_enum_tag.yml', $dumper->dump());
        } else {
            $this->assertStringEqualsGeneratedFile('services_with_enumeration.yml', $dumper->dump());
        }
    }

    #[DataProvider('provideDefaultClasses')]
    public function testDumpHandlesDefaultAttribute($class, $expectedFile)
    {
        $container = new ContainerBuilder();
        $container
            ->register('foo', $class)
            ->setPublic(true)
            ->setAutowired(true)
            ->setArguments([2 => true]);

        (new AutowirePass())->process($container);

        $dumper = new YamlDumper($container);

        $this->assertStringEqualsGeneratedFile($expectedFile, $dumper->dump());
    }

    public static function provideDefaultClasses()
    {
        yield [FooClassWithDefaultArrayAttribute::class, 'services_with_default_array.yml'];
        yield [FooClassWithDefaultObjectAttribute::class, 'services_with_default_object.yml'];
        yield [FooClassWithDefaultEnumAttribute::class, 'services_with_default_enumeration.yml'];
    }

    public function testDumpAliasOfAliasKeepsItsOwnFlags()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass');
        $container->setAlias('private_alias', 'foo');
        $container->setAlias('public_alias', 'private_alias')->setPublic(true);
        $container->setAlias('deprecated_alias', 'public_alias')->setDeprecated('vendor/package', '1.1', 'The "%alias_id%" alias is deprecated.');
        $container->setAlias('alias_of_deprecated', 'deprecated_alias');

        $this->assertStringContainsString(<<<'EOYAML'
                private_alias: '@foo'
                public_alias:
                    alias: foo
                    public: true
                deprecated_alias:
                    alias: foo
                    deprecated:
                        package: vendor/package
                        version: '1.1'
                        message: 'The "%alias_id%" alias is deprecated.'
                alias_of_deprecated: '@foo'

            EOYAML,
            (new YamlDumper($container))->dump()
        );
    }

    public function testDumpServiceWithAbstractArgument()
    {
        $container = new ContainerBuilder();
        $container->register(FooWithAbstractArgument::class, FooWithAbstractArgument::class)
            ->setArgument('$baz', new AbstractArgument('should be defined by Pass'))
            ->setArgument('$bar', 'test');

        $dumper = new YamlDumper($container);
        $this->assertStringEqualsGeneratedFile('services_with_abstract_argument.yml', $dumper->dump());
    }

    public function testDumpNonScalarTags()
    {
        $container = include self::$fixturesPath.'/containers/container_non_scalar_tags.php';
        $dumper = new YamlDumper($container);

        $this->assertStringEqualsGeneratedFile('services_with_array_tags.yml', $dumper->dump());
    }

    public function testDumpResolvedEnvPlaceholders()
    {
        $container = new ContainerBuilder();
        $container->setParameter('%env(PARAMETER_NAME)%', '%env(PARAMETER_VALUE)%');
        $container
            ->register('service', '%env(SERVICE_CLASS)%')
            ->setFile('%env(SERVICE_FILE)%')
            ->addArgument('%env(SERVICE_ARGUMENT)%')
            ->setProperty('%env(SERVICE_PROPERTY_NAME)%', '%env(SERVICE_PROPERTY_VALUE)%')
            ->addMethodCall('%env(SERVICE_METHOD_NAME)%', ['%env(SERVICE_METHOD_ARGUMENT)%'])
            ->setFactory('%env(SERVICE_FACTORY)%')
            ->setConfigurator('%env(SERVICE_CONFIGURATOR)%')
            ->setPublic(true)
        ;
        $container->compile();
        $dumper = new YamlDumper($container);

        $this->assertStringEqualsGeneratedFile('container_with_env_placeholders.yml', $dumper->dump());
    }

    private function assertEqualYamlStructure(string $expected, string $yaml, string $message = '')
    {
        $parser = new Parser();

        $this->assertEquals($parser->parse($expected, Yaml::PARSE_CUSTOM_TAGS), $parser->parse($yaml, Yaml::PARSE_CUSTOM_TAGS), $message);
    }

    private static function assertStringEqualsGeneratedFile(string $expectedFile, string $dumpedCode): void
    {
        $expectedFile = self::$fixturesPath.'/yaml/'.$expectedFile;

        if ($_ENV['TEST_GENERATE_FIXTURES'] ?? false) {
            file_put_contents($expectedFile, $dumpedCode);
            self::markTestIncomplete('TEST_GENERATE_FIXTURES is set');
        }

        self::assertStringEqualsFile($expectedFile, $dumpedCode);
    }
}
