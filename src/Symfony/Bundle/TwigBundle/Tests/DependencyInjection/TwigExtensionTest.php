<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\TwigBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Bundle\TwigBundle\DependencyInjection\Compiler\RuntimeLoaderPass;
use Symfony\Bundle\TwigBundle\DependencyInjection\TwigExtension;
use Symfony\Bundle\TwigBundle\Tests\DependencyInjection\AcmeBundle\AcmeBundle;
use Symfony\Bundle\TwigBundle\Tests\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Twig\Environment;

class TwigExtensionTest extends TestCase
{
    public function testLoadEmptyConfiguration()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $container->loadFromExtension('twig');
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        $this->assertContains('form_div_layout.html.twig', $container->getParameter('twig.form.resources'), '->load() includes default template for form resources');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals('%kernel.cache_dir%/twig', $options['cache'], '->load() sets default value for cache option');
        $this->assertEquals('%kernel.charset%', $options['charset'], '->load() sets default value for charset option');
        $this->assertEquals('%kernel.debug%', $options['debug'], '->load() sets default value for debug option');

        if (class_exists(Mailer::class)) {
            $this->assertCount(2, $container->getDefinition('twig.mime_body_renderer')->getArguments());
        }

        if (interface_exists(ValidatorInterface::class)) {
            $this->assertTrue($container->hasDefinition('twig.validator'));
        } else {
            $this->assertFalse($container->hasDefinition('twig.validator'));
        }
    }

    #[DataProvider('getFormatsAndBuildDir')]
    public function testLoadFullConfiguration(string $format, ?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'full', $format);
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Form resources
        $resources = $container->getParameter('twig.form.resources');
        $this->assertContains('form_div_layout.html.twig', $resources, '->load() includes default template for form resources');
        $this->assertContains('MyBundle::form.html.twig', $resources, '->load() merges new templates into form resources');

        // Globals
        $calls = $container->getDefinition('twig')->getMethodCalls();
        $this->assertEquals('app', $calls[0][1][0], '->load() registers services as Twig globals');
        $this->assertEquals(new Reference('twig.app_variable'), $calls[0][1][1]);
        $this->assertEquals('foo', $calls[2][1][0], '->load() registers services as Twig globals');
        $this->assertEquals(new Reference('bar'), $calls[2][1][1], '->load() registers services as Twig globals');
        $this->assertEquals('baz', $calls[3][1][0], '->load() registers variables as Twig globals');
        $this->assertEquals('@qux', $calls[3][1][1], '->load() allows escaping of service identifiers');
        $this->assertEquals('pi', $calls[4][1][0], '->load() registers variables as Twig globals');
        $this->assertEquals(3.14, $calls[4][1][1], '->load() registers variables as Twig globals');
        $this->assertEquals('bad', $calls[5][1][0], '->load() registers variables as Twig globals');
        $this->assertEquals(['key' => 'foo'], $calls[5][1][1], '->load() registers variables as Twig globals');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertFalse($options['auto_reload'], '->load() sets the auto_reload option');
        $this->assertSame('name', $options['autoescape'], '->load() sets the autoescape option');
        $this->assertArrayNotHasKey('base_template_class', $options, '->load() does not set the base_template_class if none is provided');
        $this->assertEquals('ISO-8859-1', $options['charset'], '->load() sets the charset option');
        $this->assertTrue($options['debug'], '->load() sets the debug option');
        $this->assertTrue($options['strict_variables'], '->load() sets the strict_variables option');
        $this->assertEquals(null !== $buildDir ? new Reference('twig.template_cache.chain') : '%kernel.cache_dir%/twig', $options['cache'], '->load() sets the cache option');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('getXmlBuildDir')]
    public function testLoadFullXmlConfiguration(?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'full', 'xml');
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Form resources
        $resources = $container->getParameter('twig.form.resources');
        $this->assertContains('form_div_layout.html.twig', $resources, '->load() includes default template for form resources');
        $this->assertContains('MyBundle::form.html.twig', $resources, '->load() merges new templates into form resources');

        // Globals
        $calls = $container->getDefinition('twig')->getMethodCalls();
        $this->assertEquals('app', $calls[0][1][0], '->load() registers services as Twig globals');
        $this->assertEquals(new Reference('twig.app_variable'), $calls[0][1][1]);
        $this->assertEquals('foo', $calls[2][1][0], '->load() registers services as Twig globals');
        $this->assertEquals(new Reference('bar'), $calls[2][1][1], '->load() registers services as Twig globals');
        $this->assertEquals('baz', $calls[3][1][0], '->load() registers variables as Twig globals');
        $this->assertEquals('@qux', $calls[3][1][1], '->load() allows escaping of service identifiers');
        $this->assertEquals('pi', $calls[4][1][0], '->load() registers variables as Twig globals');
        $this->assertEquals(3.14, $calls[4][1][1], '->load() registers variables as Twig globals');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertFalse($options['auto_reload'], '->load() sets the auto_reload option');
        $this->assertSame('name', $options['autoescape'], '->load() sets the autoescape option');
        $this->assertArrayNotHasKey('base_template_class', $options, '->load() does not set the base_template_class if none is provided');
        $this->assertEquals('ISO-8859-1', $options['charset'], '->load() sets the charset option');
        $this->assertTrue($options['debug'], '->load() sets the debug option');
        $this->assertTrue($options['strict_variables'], '->load() sets the strict_variables option');
        $this->assertEquals(null !== $buildDir ? new Reference('twig.template_cache.chain') : '%kernel.cache_dir%/twig', $options['cache'], '->load() sets the cache option');
    }

    #[DataProvider('getFormatsAndBuildDir')]
    public function testLoadNoCacheConfiguration(string $format, ?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'no-cache', $format);
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertFalse($options['cache'], '->load() sets cache option to false');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('getXmlBuildDir')]
    public function testLoadNoCacheXmlConfiguration(?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'no-cache', 'xml');
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertFalse($options['cache'], '->load() sets cache option to false');
    }

    #[DataProvider('getFormatsAndBuildDir')]
    public function testLoadPathCacheConfiguration(string $format, ?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'path-cache', $format);
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertSame('random-path', $options['cache'], '->load() sets cache option to string path');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('getXmlBuildDir')]
    public function testLoadPathCacheXmlConfiguration(?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'path-cache', 'xml');
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertSame('random-path', $options['cache'], '->load() sets cache option to string path');
    }

    #[DataProvider('getFormatsAndBuildDir')]
    public function testLoadProdCacheConfiguration(string $format, ?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'prod-cache', $format);
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals(null !== $buildDir ? new Reference('twig.template_cache.chain') : '%kernel.cache_dir%/twig', $options['cache'], '->load() sets cache option to CacheChain reference');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('getXmlBuildDir')]
    public function testLoadProdCacheXmlConfiguration(?string $buildDir)
    {
        $container = $this->createContainer($buildDir);
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'prod-cache', 'xml');
        $this->compileContainer($container);

        $this->assertEquals(Environment::class, $container->getDefinition('twig')->getClass(), '->load() loads the twig.php file');

        // Twig options
        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals(null !== $buildDir ? new Reference('twig.template_cache.chain') : '%kernel.cache_dir%/twig', $options['cache'], '->load() sets cache option to CacheChain reference');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('getFormats')]
    public function testLoadCustomBaseTemplateClassConfiguration(string $format)
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());

        $this->expectUserDeprecationMessage('Since symfony/twig-bundle 7.1: The child node "base_template_class" at path "twig" is deprecated.');

        $this->loadFromFile($container, 'templateClass', $format);
        $this->compileContainer($container);

        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals('stdClass', $options['base_template_class'], '->load() sets the base_template_class option');
    }

    #[DataProvider('getFormats')]
    public function testLoadCustomTemplateEscapingGuesserConfiguration(string $format)
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'customTemplateEscapingGuesser', $format);
        $this->compileContainer($container);

        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals([new Reference('my_project.some_bundle.template_escaping_guesser'), 'guess'], $options['autoescape']);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testLoadCustomTemplateEscapingGuesserXmlConfiguration()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'customTemplateEscapingGuesser', 'xml');
        $this->compileContainer($container);

        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals([new Reference('my_project.some_bundle.template_escaping_guesser'), 'guess'], $options['autoescape']);
    }

    #[DataProvider('getFormats')]
    public function testLoadDefaultTemplateEscapingGuesserConfiguration(string $format)
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'empty', $format);
        $this->compileContainer($container);

        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals('name', $options['autoescape']);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testLoadDefaultTemplateEscapingGuesserXmlConfiguration()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'empty', 'xml');
        $this->compileContainer($container);

        $options = $container->getDefinition('twig')->getArgument(1);
        $this->assertEquals('name', $options['autoescape']);
    }

    #[DataProvider('getFormats')]
    public function testLoadCustomDateFormats(string $fileFormat)
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'formats', $fileFormat);
        $this->compileContainer($container);

        $environmentConfigurator = $container->getDefinition('twig.configurator.environment');

        $this->assertSame('Y-m-d', $environmentConfigurator->getArgument(0));
        $this->assertSame('%d', $environmentConfigurator->getArgument(1));
        $this->assertSame('Europe/Berlin', $environmentConfigurator->getArgument(2));
        $this->assertSame(2, $environmentConfigurator->getArgument(3));
        $this->assertSame(',', $environmentConfigurator->getArgument(4));
        $this->assertSame('.', $environmentConfigurator->getArgument(5));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testLoadXmlCustomDateFormats()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'formats', 'xml');
        $this->compileContainer($container);

        $environmentConfigurator = $container->getDefinition('twig.configurator.environment');

        $this->assertSame('Y-m-d', $environmentConfigurator->getArgument(0));
        $this->assertSame('%d', $environmentConfigurator->getArgument(1));
        $this->assertSame('Europe/Berlin', $environmentConfigurator->getArgument(2));
        $this->assertSame(2, $environmentConfigurator->getArgument(3));
        $this->assertSame(',', $environmentConfigurator->getArgument(4));
        $this->assertSame('.', $environmentConfigurator->getArgument(5));
    }

    public function testGlobalsWithDifferentTypesAndValues()
    {
        $globals = [
            'array' => [],
            'false' => false,
            'float' => 2.0,
            'integer' => 3,
            'null' => null,
            'object' => new \stdClass(),
            'string' => 'foo',
            'true' => true,
        ];

        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $container->loadFromExtension('twig', [
            'globals' => $globals,
        ]);
        $this->compileContainer($container);

        $calls = $container->getDefinition('twig')->getMethodCalls();
        foreach (\array_slice($calls, 2) as $call) {
            $this->assertEquals(key($globals), $call[1][0]);
            $this->assertSame(current($globals), $call[1][1]);

            next($globals);
        }
    }

    #[DataProvider('getFormats')]
    public function testTwigLoaderPaths(string $format)
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'full', $format);
        $this->loadFromFile($container, 'extra', $format);
        $this->compileContainer($container);

        $def = $container->getDefinition('twig.loader.native_filesystem');
        $paths = [];
        foreach ($def->getMethodCalls() as $call) {
            if ('addPath' === $call[0] && !str_contains($call[1][0], 'Form')) {
                $paths[] = $call[1];
            }
        }

        $this->assertEquals([
            ['path1'],
            ['path2'],
            ['namespaced_path1', 'namespace1'],
            ['namespaced_path2', 'namespace2'],
            ['namespaced_path3', 'namespace3'],
            [__DIR__.'/Fixtures/templates/bundles/AcmeBundle', 'Acme'],
            [__DIR__.'/AcmeBundle/Resources/views', 'Acme'],
            [__DIR__.'/AcmeBundle/Resources/views', '!Acme'],
            [__DIR__.'/Fixtures/templates'],
        ], $paths);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTwigXmlLoaderPaths()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'full', 'xml');
        $this->loadFromFile($container, 'extra', 'xml');
        $this->compileContainer($container);

        $def = $container->getDefinition('twig.loader.native_filesystem');
        $paths = [];
        foreach ($def->getMethodCalls() as $call) {
            if ('addPath' === $call[0] && !str_contains($call[1][0], 'Form')) {
                $paths[] = $call[1];
            }
        }

        $this->assertEquals([
            ['path1'],
            ['path2'],
            ['namespaced_path1', 'namespace1'],
            ['namespaced_path2', 'namespace2'],
            ['namespaced_path3', 'namespace3'],
            [__DIR__.'/Fixtures/templates/bundles/AcmeBundle', 'Acme'],
            [__DIR__.'/AcmeBundle/Resources/views', 'Acme'],
            [__DIR__.'/AcmeBundle/Resources/views', '!Acme'],
            [__DIR__.'/Fixtures/templates'],
        ], $paths);
    }

    public static function getFormats(): array
    {
        return [
            ['php'],
            ['yml'],
        ];
    }

    public static function getFormatsAndBuildDir(): array
    {
        return [
            ['php', null],
            ['php', __DIR__.'/build'],
            ['yml', null],
            ['yml', __DIR__.'/build'],
        ];
    }

    public static function getXmlBuildDir(): array
    {
        return [
            [null],
            [__DIR__.'/build'],
        ];
    }

    #[DataProvider('stopwatchExtensionAvailabilityProvider')]
    public function testStopwatchExtensionAvailability(bool $debug, bool $stopwatchEnabled, bool $expected)
    {
        $container = $this->createContainer();
        $container->setParameter('kernel.debug', $debug);
        if ($stopwatchEnabled) {
            $container->register('debug.stopwatch', Stopwatch::class);
        }
        $container->registerExtension(new TwigExtension());
        $container->loadFromExtension('twig');
        $container->setAlias('test.twig.extension.debug.stopwatch', 'twig.extension.debug.stopwatch')->setPublic(true);
        $this->compileContainer($container);

        $tokenParsers = $container->get('test.twig.extension.debug.stopwatch')->getTokenParsers();
        $stopwatchIsAvailable = new \ReflectionProperty($tokenParsers[0], 'stopwatchIsAvailable');

        $this->assertSame($expected, $stopwatchIsAvailable->getValue($tokenParsers[0]));
    }

    public static function stopwatchExtensionAvailabilityProvider(): array
    {
        return [
            'debug-and-stopwatch-enabled' => [true, true, true],
            'only-stopwatch-enabled' => [false, true, false],
            'only-debug-enabled' => [true, false, false],
            'debug-and-stopwatch-disabled' => [false, false, false],
        ];
    }

    public function testProfilerExtensionIsReset()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $container->loadFromExtension('twig');
        $this->compileContainer($container);

        $this->assertSame([['method' => 'reset', 'on_invalid' => 'ignore']], $container->getDefinition('twig.extension.profiler')->getTag('kernel.reset'));
    }

    public function testRuntimeLoader()
    {
        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $container->loadFromExtension('twig');
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('debug.file_link_format', 'test');
        $container->setParameter('foo', 'FooClass');
        $container->register('http_kernel', 'FooClass');
        $container->register('foo', '%foo%')->addTag('twig.runtime');
        $container->register('error_renderer.html', HtmlErrorRenderer::class);
        $container->addCompilerPass(new RuntimeLoaderPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $loader = $container->getDefinition('twig.runtime_loader');
        $args = $container->getDefinition((string) $loader->getArgument(0))->getArgument(0);
        $this->assertArrayHasKey(FormRenderer::class, $args);
        $this->assertArrayHasKey('FooClass', $args);
        $this->assertEquals('twig.form.renderer', $args[FormRenderer::class]->getValues()[0]);
        $this->assertEquals('foo', $args['FooClass']->getValues()[0]);
    }

    #[DataProvider('getFormats')]
    public function testCustomHtmlToTextConverterService(string $format)
    {
        if (!class_exists(Mailer::class)) {
            $this->markTestSkipped('The "twig.mime_body_renderer" service requires the Mailer component');
        }

        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'mailer', $format);
        $this->compileContainer($container);

        $bodyRenderer = $container->getDefinition('twig.mime_body_renderer');
        $this->assertCount(3, $bodyRenderer->getArguments());
        $this->assertEquals(new Reference('my_converter'), $bodyRenderer->getArgument('$converter'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testXmlCustomHtmlToTextConverterService()
    {
        if (!class_exists(Mailer::class)) {
            $this->markTestSkipped('The "twig.mime_body_renderer" service requires the Mailer component');
        }

        $container = $this->createContainer();
        $container->registerExtension(new TwigExtension());
        $this->loadFromFile($container, 'mailer', 'xml');
        $this->compileContainer($container);

        $bodyRenderer = $container->getDefinition('twig.mime_body_renderer');
        $this->assertCount(3, $bodyRenderer->getArguments());
        $this->assertEquals(new Reference('my_converter'), $bodyRenderer->getArgument('$converter'));
    }

    public function testDefaultPathContainingAPercentSign()
    {
        // two percent signs are required: "%2Fother%" is what the parameter bag reads as a reference
        $projectDir = sys_get_temp_dir().'/sf_twig-bundle_'.hash('xxh32', __FILE__).'/my%2Fother%2Fbranch';
        @mkdir($projectDir.'/templates', 0o777, true);

        try {
            $container = $this->createContainer(projectDir: $projectDir);
            $container->registerExtension(new TwigExtension());
            $container->loadFromExtension('twig', ['default_path' => '%kernel.project_dir%/templates']);
            $this->compileContainer($container);

            $paths = [];
            foreach ($container->getDefinition('twig.loader.native_filesystem')->getMethodCalls() as $call) {
                if ('addPath' === $call[0] && 1 === \count($call[1])) {
                    $paths[] = str_replace('%%', '%', $call[1][0]);
                }
            }

            $this->assertContains($projectDir.'/templates', $paths);
        } finally {
            (new Filesystem())->remove(\dirname($projectDir));
        }
    }

    private function createContainer(?string $buildDir = null, ?string $projectDir = null): ContainerBuilder
    {
        $projectDir ??= __DIR__;
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.cache_dir' => __DIR__,
            'kernel.build_dir' => $buildDir ?? __DIR__,
            'kernel.project_dir' => str_replace('%', '%%', $projectDir),
            'kernel.charset' => 'UTF-8',
            'kernel.debug' => false,
            'kernel.bundles' => [
                'AcmeBundle' => AcmeBundle::class,
            ],
            'kernel.bundles_metadata' => [
                'AcmeBundle' => [
                    'namespace' => 'Symfony\Bundle\TwigBundle\Tests\DependencyInjection\AcmeBundle',
                    'path' => __DIR__.'/AcmeBundle',
                ],
            ],
        ]));

        return $container;
    }

    private function compileContainer(ContainerBuilder $container): void
    {
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();
    }

    private function loadFromFile(ContainerBuilder $container, string $file, string $format): void
    {
        $locator = new FileLocator(__DIR__.'/Fixtures/'.$format);

        $loader = match ($format) {
            'php' => new PhpFileLoader($container, $locator),
            'xml' => new XmlFileLoader($container, $locator),
            'yml' => new YamlFileLoader($container, $locator),
        };

        $loader->load($file.'.'.$format);
    }
}
