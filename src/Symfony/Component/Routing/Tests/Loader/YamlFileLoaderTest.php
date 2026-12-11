<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Loader;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\FileLocatorInterface;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\Routing\Controller\RedirectController;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Loader\DirectoryLoader;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\Loader\Psr4DirectoryLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Tests\Fixtures\Psr4Controllers\MyController;
use Symfony\Component\Routing\Tests\Fixtures\TraceableAttributeClassLoader;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

class YamlFileLoaderTest extends TestCase
{
    public function testSupports()
    {
        $loader = new YamlFileLoader($this->createStub(FileLocatorInterface::class));

        $this->assertTrue($loader->supports('foo.yml'), '->supports() returns true if the resource is loadable');
        $this->assertTrue($loader->supports('foo.yaml'), '->supports() returns true if the resource is loadable');
        $this->assertFalse($loader->supports('foo.foo'), '->supports() returns true if the resource is loadable');

        $this->assertTrue($loader->supports('foo.yml', 'yaml'), '->supports() checks the resource type if specified');
        $this->assertTrue($loader->supports('foo.yaml', 'yaml'), '->supports() checks the resource type if specified');
        $this->assertFalse($loader->supports('foo.yml', 'foo'), '->supports() checks the resource type if specified');
    }

    public function testLoadDoesNothingIfEmpty()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $collection = $loader->load('empty.yml');

        $this->assertEquals([], $collection->all());
        $this->assertEquals([new FileResource(realpath(__DIR__.'/../Fixtures/empty.yml'))], $collection->getResources());
    }

    #[DataProvider('getPathsToInvalidFiles')]
    public function testLoadThrowsExceptionWithInvalidFile(string $filePath)
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));

        $this->expectException(\InvalidArgumentException::class);

        $loader->load($filePath);
    }

    public static function getPathsToInvalidFiles()
    {
        return [
            ['nonvalid.yml'],
            ['nonvalid2.yml'],
            ['incomplete.yml'],
            ['nonvalidkeys.yml'],
            ['nonesense_resource_plus_path.yml'],
            ['nonesense_type_without_resource.yml'],
            ['bad_format.yml'],
            ['alias/invalid-alias.yaml'],
            ['alias/invalid-deprecated-no-package.yaml'],
            ['alias/invalid-deprecated-no-version.yaml'],
        ];
    }

    public function testLoadSpecialRouteName()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $routeCollection = $loader->load('special_route_name.yml');
        $route = $routeCollection->get('#$péß^a|');

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('/true', $route->getPath());
    }

    public function testLoadWithRoute()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $routeCollection = $loader->load('validpattern.yml');
        $route = $routeCollection->get('blog_show');

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('/blog/{slug}', $route->getPath());
        $this->assertSame('{locale}.example.com', $route->getHost());
        $this->assertSame('MyBundle:Blog:show', $route->getDefault('_controller'));
        $this->assertSame('\w+', $route->getRequirement('locale'));
        $this->assertSame('RouteCompiler', $route->getOption('compiler_class'));
        $this->assertEquals(['GET', 'POST', 'PUT', 'OPTIONS'], $route->getMethods());
        $this->assertEquals(['https'], $route->getSchemes());
        $this->assertEquals('context.getMethod() == "GET"', $route->getCondition());
        $this->assertTrue($route->getDefault('_stateless'));
        $this->assertSame('api', $route->getDefault('_firewall'));
    }

    public function testLoadWithResource()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $routeCollection = $loader->load('validresource.yml');
        $routes = $routeCollection->all();

        $this->assertCount(2, $routes, 'Two routes are loaded');
        $this->assertContainsOnlyInstancesOf(Route::class, $routes);

        foreach ($routes as $route) {
            $this->assertSame('/{foo}/blog/{slug}', $route->getPath());
            $this->assertSame('123', $route->getDefault('foo'));
            $this->assertSame('\d+', $route->getRequirement('foo'));
            $this->assertSame('bar', $route->getOption('foo'));
            $this->assertSame('', $route->getHost());
            $this->assertSame('context.getMethod() == "POST"', $route->getCondition());
        }
    }

    public function testLoadWithAddCondition()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $routeCollection = $loader->load('add_condition.yml');

        $this->assertSame('(context.getMethod() == "GET") and (request.isSecure())', $routeCollection->get('route_with_conditions')->getCondition());
        $this->assertSame('(context.getMethod() == "GET") and (request.isSecure())', $routeCollection->get('added_blog_show')->getCondition());
        $this->assertSame('request.isSecure()', $routeCollection->get('added_blog_show_inherited')->getCondition());
        $this->assertSame('(context.getMethod() == "POST") and (request.isSecure())', $routeCollection->get('replaced_blog_show')->getCondition());
    }

    public function testLoadRouteWithControllerAttribute()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller']));
        $routeCollection = $loader->load('routing.yml');

        $route = $routeCollection->get('app_homepage');

        $this->assertSame('AppBundle:Homepage:show', $route->getDefault('_controller'));
    }

    public function testLoadRouteWithoutControllerAttribute()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller']));
        $routeCollection = $loader->load('routing.yml');

        $route = $routeCollection->get('app_logout');

        $this->assertNull($route->getDefault('_controller'));
    }

    public function testLoadRouteWithControllerSetInDefaults()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller']));
        $routeCollection = $loader->load('routing.yml');

        $route = $routeCollection->get('app_blog');

        $this->assertSame('AppBundle:Blog:list', $route->getDefault('_controller'));
    }

    public function testOverrideControllerInDefaults()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/The routing file "[^"]*" must not specify both the "controller" key and the defaults key "_controller" for "app_blog"/');

        $loader->load('override_defaults.yml');
    }

    public function testLoadRoutesWithControllerShortcuts()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller_shortcuts']));
        $routeCollection = $loader->load('routing.yml');

        $this->assertSame(['maxAge' => 300, '_template' => 'pages/faq.html.twig'], $routeCollection->get('faq')->getDefaults());
        $this->assertSame([
            'page' => 'configuration/front_controllers_and_kernel',
            '_fragment' => 'debug-mode',
            '_controller' => RedirectController::class.'::redirectAction',
            'route' => 'doc_page',
        ], $routeCollection->get('doc_debug_mode')->getDefaults());
        $this->assertSame(['_controller' => RedirectController::class.'::urlRedirectAction', 'path' => '/doc/current/{page}'], $routeCollection->get('doc_index')->getDefaults());
        $this->assertSame(['_controller' => RedirectController::class.'::urlRedirectAction', 'path' => 'https://example.com/some/path'], $routeCollection->get('external')->getDefaults());
    }

    #[DataProvider('provideInvalidControllerShortcuts')]
    public function testLoadThrowsExceptionWithInvalidControllerShortcut(string $file, string $message)
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller_shortcuts']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $loader->load($file);
    }

    public static function provideInvalidControllerShortcuts(): iterable
    {
        yield ['template_with_controller.yml', 'must not specify both the "template" key and a controller for "faq".'];
        yield ['redirect_with_controller_default.yml', 'must not specify both the "redirect_to" key and a controller for "external".'];
        yield ['two_shortcuts.yml', 'must not specify more than one of the "redirect_to_route", "redirect_to" keys for "doc".'];
        yield ['import_with_shortcut.yml', 'The "template" key for the import "pages" in'];
        yield ['template_with_template_default.yml', 'must not specify both the "template" key and the defaults key "_template" for "faq".'];
        yield ['redirect_to_route_with_route_default.yml', 'must not specify both the "redirect_to_route" key and the defaults key "route" for "doc".'];
        yield ['redirect_to_with_path_default.yml', 'must not specify both the "redirect_to" key and the defaults key "path" for "doc".'];
        yield ['redirect_to_route_with_route_placeholder.yml', 'must not specify both the "redirect_to_route" key and a "{route}" placeholder for "doc".'];
        yield ['redirect_to_route_with_mapped_route_placeholder.yml', 'must not specify both the "redirect_to_route" key and a "{route}" placeholder for "doc".'];
        yield ['redirect_to_with_path_placeholder.yml', 'must not specify both the "redirect_to" key and a "{path}" placeholder for "go".'];
        yield ['redirect_to_with_mapped_path_placeholder.yml', 'must not specify both the "redirect_to" key and a "{path}" placeholder for "go".'];
        yield ['redirect_to_with_path_host_placeholder.yml', 'must not specify both the "redirect_to" key and a "{path}" placeholder for "go".'];
    }

    #[DataProvider('provideFilesImportingRoutesWithControllers')]
    public function testImportRouteWithController($file)
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller']));
        $routeCollection = $loader->load($file);

        $route = $routeCollection->get('app_homepage');
        $this->assertSame('FrameworkBundle:Template:template', $route->getDefault('_controller'));

        $route = $routeCollection->get('app_blog');
        $this->assertSame('FrameworkBundle:Template:template', $route->getDefault('_controller'));

        $route = $routeCollection->get('app_logout');
        $this->assertSame('FrameworkBundle:Template:template', $route->getDefault('_controller'));
    }

    public static function provideFilesImportingRoutesWithControllers()
    {
        yield ['import_controller.yml'];
        yield ['import__controller.yml'];
    }

    public function testImportWithOverriddenController()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/controller']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/The routing file "[^"]*" must not specify both the "controller" key and the defaults key "_controller" for "_static"/');

        $loader->load('import_override_defaults.yml');
    }

    public function testImportRouteWithGlobMatchingSingleFile()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/glob']));
        $routeCollection = $loader->load('import_single.yml');

        $route = $routeCollection->get('bar_route');
        $this->assertSame('AppBundle:Bar:view', $route->getDefault('_controller'));
    }

    public function testImportRouteWithGlobMatchingMultipleFiles()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/glob']));
        $routeCollection = $loader->load('import_multiple.yml');

        $route = $routeCollection->get('bar_route');
        $this->assertSame('AppBundle:Bar:view', $route->getDefault('_controller'));

        $route = $routeCollection->get('baz_route');
        $this->assertSame('AppBundle:Baz:view', $route->getDefault('_controller'));

        $this->assertContainsEquals(new GlobResource(__DIR__.'/../Fixtures/glob', '/ba?.yml', false), $routeCollection->getResources());
    }

    public function testImportRouteWithNamePrefix()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/import_with_name_prefix']));
        $routeCollection = $loader->load('routing.yml');

        $this->assertNotNull($routeCollection->get('app_blog'));
        $this->assertEquals('/blog', $routeCollection->get('app_blog')->getPath());
        $this->assertNotNull($routeCollection->get('api_app_blog'));
        $this->assertEquals('/api/blog', $routeCollection->get('api_app_blog')->getPath());
    }

    public function testRedirectToRouteKeepsItsTargetInAnImportWithANamePrefix()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/redirect_to_route_with_name_prefix']));
        $routes = $loader->load('routing.yml');

        $this->assertSame('home', $routes->get('legacy_old_home')->getDefault('route'));
    }

    public function testRemoteSourcesAreNotAccepted()
    {
        $loader = new YamlFileLoader(new FileLocatorStub());
        $this->expectException(\InvalidArgumentException::class);
        $loader->load('http://remote.com/here.yml');
    }

    public function testLoadingRouteWithDefaults()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $routes = $loader->load('defaults.yml');

        $this->assertCount(1, $routes);

        $defaultsRoute = $routes->get('defaults');

        $this->assertSame('/defaults', $defaultsRoute->getPath());
        $this->assertSame('en', $defaultsRoute->getDefault('_locale'));
        $this->assertSame('html', $defaultsRoute->getDefault('_format'));
        $this->assertTrue($defaultsRoute->getDefault('_stateless'));
    }

    public function testLoadingImportedRoutesWithDefaults()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));
        $routes = $loader->load('importer-with-defaults.yml');

        $this->assertCount(2, $routes);

        $expectedRoutes = new RouteCollection();
        $expectedRoutes->add('one', $localeRoute = new Route('/defaults/one'));
        $localeRoute->setDefault('_locale', 'g_locale');
        $localeRoute->setDefault('_format', 'g_format');
        $localeRoute->setDefault('_stateless', true);
        $expectedRoutes->add('two', $formatRoute = new Route('/defaults/two'));
        $formatRoute->setDefault('_locale', 'g_locale');
        $formatRoute->setDefault('_format', 'g_format');
        $formatRoute->setDefault('_stateless', true);
        $formatRoute->setDefault('specific', 'imported');

        $expectedRoutes->addResource(new FileResource(__DIR__.'/../Fixtures/imported-with-defaults.yml'));
        $expectedRoutes->addResource(new FileResource(__DIR__.'/../Fixtures/importer-with-defaults.yml'));

        $this->assertEquals($expectedRoutes, $routes);
    }

    public function testLoadingUtf8Route()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('utf8.yml');

        $this->assertCount(2, $routes);

        $expectedRoutes = new RouteCollection();
        $expectedRoutes->add('some_route', new Route('/'));

        $expectedRoutes->add('some_utf8_route', $route = new Route('/utf8'));
        $route->setOption('utf8', true);

        $expectedRoutes->addResource(new FileResource(__DIR__.'/../Fixtures/localized/utf8.yml'));

        $this->assertEquals($expectedRoutes, $routes);
    }

    public function testLoadingUtf8ImportedRoutes()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('importer-with-utf8.yml');

        $this->assertCount(2, $routes);

        $expectedRoutes = new RouteCollection();
        $expectedRoutes->add('utf8_one', $one = new Route('/one'));
        $one->setOption('utf8', true);

        $expectedRoutes->add('utf8_two', $two = new Route('/two'));
        $two->setOption('utf8', true);

        $expectedRoutes->addResource(new FileResource(__DIR__.'/../Fixtures/localized/imported-with-utf8.yml'));
        $expectedRoutes->addResource(new FileResource(__DIR__.'/../Fixtures/localized/importer-with-utf8.yml'));

        $this->assertEquals($expectedRoutes, $routes);
    }

    public function testLoadingLocalizedRoute()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('localized-route.yml');

        $this->assertCount(3, $routes);
    }

    public function testImportingRoutesFromDefinition()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('importing-localized-route.yml');

        $this->assertCount(3, $routes);
        $this->assertEquals('/nl', $routes->get('home.nl')->getPath());
        $this->assertEquals('/en', $routes->get('home.en')->getPath());
        $this->assertEquals('/here', $routes->get('not_localized')->getPath());
    }

    public function testImportingRoutesWithLocales()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('importer-with-locale.yml');

        $this->assertCount(2, $routes);
        $this->assertEquals('/nl/voorbeeld', $routes->get('imported.nl')->getPath());
        $this->assertEquals('/en/example', $routes->get('imported.en')->getPath());

        $this->assertEquals('nl', $routes->get('imported.nl')->getRequirement('_locale'));
        $this->assertEquals('en', $routes->get('imported.en')->getRequirement('_locale'));
    }

    public function testImportingNonLocalizedRoutesWithLocales()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('importer-with-locale-imports-non-localized-route.yml');

        $this->assertCount(2, $routes);
        $this->assertEquals('/nl/imported', $routes->get('imported.nl')->getPath());
        $this->assertEquals('/en/imported', $routes->get('imported.en')->getPath());

        $this->assertSame('nl', $routes->get('imported.nl')->getRequirement('_locale'));
        $this->assertSame('en', $routes->get('imported.en')->getRequirement('_locale'));
    }

    public function testImportingRoutesWithOfficialLocales()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('officially_formatted_locales.yml');

        $this->assertCount(3, $routes);
        $this->assertEquals('/omelette-au-fromage', $routes->get('official.fr.UTF-8')->getPath());
        $this->assertEquals('/eu-não-sou-espanhol', $routes->get('official.pt-PT')->getPath());
        $this->assertEquals('/churrasco', $routes->get('official.pt_BR')->getPath());
    }

    public function testImportingRoutesFromDefinitionMissingLocalePrefix()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $this->expectException(\InvalidArgumentException::class);
        $loader->load('missing-locale-in-importer.yml');
    }

    public function testImportingRouteWithoutPathOrLocales()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $this->expectException(\InvalidArgumentException::class);
        $loader->load('route-without-path-or-locales.yml');
    }

    public function testImportingWithControllerDefault()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/localized']));
        $routes = $loader->load('importer-with-controller-default.yml');
        $this->assertCount(3, $routes);
        $this->assertEquals('DefaultController::defaultAction', $routes->get('home.en')->getDefault('_controller'));
        $this->assertEquals('DefaultController::defaultAction', $routes->get('home.nl')->getDefault('_controller'));
        $this->assertEquals('DefaultController::defaultAction', $routes->get('not_localized')->getDefault('_controller'));
    }

    public function testImportRouteWithNoTrailingSlash()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/import_with_no_trailing_slash']));
        $routeCollection = $loader->load('routing.yml');

        $this->assertEquals('/slash/', $routeCollection->get('a_app_homepage')->getPath());
        $this->assertEquals('/no-slash', $routeCollection->get('b_app_homepage')->getPath());
    }

    public function testRequirementsWithoutPlaceholderName()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A placeholder name must be a string (0 given). Did you forget to specify the placeholder key for the requirement "\\d+" of route "foo"');

        $loader->load('requirements_without_placeholder_name.yml');
    }

    public function testImportingRoutesWithHostsInImporter()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/locale_and_host']));
        $routes = $loader->load('importer-with-host.yml');

        $expectedRoutes = require __DIR__.'/../Fixtures/locale_and_host/import-with-host-expected-collection.php';

        $this->assertEquals($expectedRoutes('yml'), $routes);
    }

    public function testImportingRoutesWithLocalesAndHostInImporter()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/locale_and_host']));
        $routes = $loader->load('importer-with-locale-and-host.yml');

        $expectedRoutes = require __DIR__.'/../Fixtures/locale_and_host/import-with-locale-and-host-expected-collection.php';

        $this->assertEquals($expectedRoutes('yml'), $routes);
    }

    public function testImportingRoutesWithoutHostInImporter()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/locale_and_host']));
        $routes = $loader->load('importer-without-host.yml');

        $expectedRoutes = require __DIR__.'/../Fixtures/locale_and_host/import-without-host-expected-collection.php';

        $this->assertEquals($expectedRoutes('yml'), $routes);
    }

    public function testImportingRoutesWithSingleHostInImporter()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/locale_and_host']));
        $routes = $loader->load('importer-with-single-host.yml');

        $expectedRoutes = require __DIR__.'/../Fixtures/locale_and_host/import-with-single-host-expected-collection.php';

        $this->assertEquals($expectedRoutes('yml'), $routes);
    }

    public function testAddingRouteWithHosts()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/locale_and_host']));
        $routes = $loader->load('route-with-hosts.yml');

        $expectedRoutes = require __DIR__.'/../Fixtures/locale_and_host/route-with-hosts-expected-collection.php';

        $this->assertEquals($expectedRoutes('yml'), $routes);
    }

    public function testWhenEnv()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures']), 'some-env');
        $routes = $loader->load('when-env.yml');

        $this->assertSame(['b', 'a'], array_keys($routes->all()));
        $this->assertSame('/b', $routes->get('b')->getPath());
        $this->assertSame('/a1', $routes->get('a')->getPath());
    }

    public function testImportingAliases()
    {
        $loader = new YamlFileLoader(new FileLocator([__DIR__.'/../Fixtures/alias']));
        $routes = $loader->load('alias.yaml');

        $expectedRoutes = require __DIR__.'/../Fixtures/alias/expected.php';

        $this->assertEquals($expectedRoutes('yaml'), $routes);
    }

    public function testPriorityWithPrefix()
    {
        new LoaderResolver([
            $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__).'/Fixtures/localized')),
            new class extends AttributeClassLoader {
                protected function configureRoute(Route $route, \ReflectionClass $class, \ReflectionMethod $method, object $attr): void
                {
                    $route->setDefault('_controller', $class->getName().'::'.$method->getName());
                }
            },
        ]);

        $routes = $loader->load('localized-prefix.yml');

        $this->assertSame(2, $routes->getPriority('important.cs'));
        $this->assertSame(2, $routes->getPriority('important.en'));
        $this->assertSame(1, $routes->getPriority('also_important'));
    }

    public function testImportingUnlocalizedRouteWithLocalizedPrefixAndHost()
    {
        new LoaderResolver([
            $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__).'/Fixtures/localized')),
            new class extends AttributeClassLoader {
                protected function configureRoute(Route $route, \ReflectionClass $class, \ReflectionMethod $method, object $attr): void
                {
                }
            },
        ]);

        $routes = $loader->load('unlocalized-route-with-localized-prefix-and-host.yml');

        $this->assertSame(['public_jwks', 'dashboard.en', 'dashboard.fr'], array_keys($routes->all()));
        $this->assertSame('/.well-known/jwks.json', $routes->get('public_jwks')->getPath());
        $this->assertSame('', $routes->get('public_jwks')->getHost());
        $this->assertFalse($routes->get('public_jwks')->getDefault('_locale'));
        $this->assertSame('/fr/dashboard', $routes->get('dashboard.fr')->getPath());
        $this->assertSame('www.example.fr', $routes->get('dashboard.fr')->getHost());
    }

    public function testImportingUnlocalizedRouteThroughNestedLocalizedPrefixes()
    {
        new LoaderResolver([
            $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__).'/Fixtures/localized')),
            new class extends AttributeClassLoader {
                protected function configureRoute(Route $route, \ReflectionClass $class, \ReflectionMethod $method, object $attr): void
                {
                }
            },
        ]);

        $routes = $loader->load('importer-of-unlocalized-route.yml');

        $this->assertSame(['public_jwks', 'dashboard.en', 'dashboard.fr'], array_keys($routes->all()));
        $this->assertSame('/.well-known/jwks.json', $routes->get('public_jwks')->getPath());
        $this->assertSame('/site/fr/dashboard', $routes->get('dashboard.fr')->getPath());
    }

    public function testYamlLocaleFalseWithLocalizedPrefixAndHost()
    {
        new LoaderResolver([
            $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__).'/Fixtures/localized')),
        ]);

        $routes = $loader->load('yaml-unlocalized-routes-with-localized-prefix-and-host.yml');

        $this->assertCount(5, $routes);
        $this->assertSame('/health', $routes->get('health')->getPath());
        $this->assertSame('', $routes->get('health')->getHost());
        $this->assertFalse($routes->get('health')->getDefault('_locale'));
        $this->assertSame('/en/dashboard', $routes->get('dashboard.en')->getPath());
        $this->assertSame('www.example.com', $routes->get('dashboard.en')->getHost());
        $this->assertSame('/fr/dashboard', $routes->get('dashboard.fr')->getPath());
        $this->assertSame('www.example.fr', $routes->get('dashboard.fr')->getHost());

        $this->assertSame('/health', $routes->get('imported_health')->getPath());
        $this->assertFalse($routes->get('imported_health')->getDefault('_locale'));
        $this->assertSame('/dashboard', $routes->get('imported_dashboard')->getPath());
        $this->assertSame('', $routes->get('imported_dashboard')->getHost());
        $this->assertFalse($routes->get('imported_dashboard')->getDefault('_locale'));
    }

    public function testPriorityWithHost()
    {
        new LoaderResolver([
            $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__).'/Fixtures/locale_and_host')),
            new class extends AttributeClassLoader {
                protected function configureRoute(
                    Route $route,
                    \ReflectionClass $class,
                    \ReflectionMethod $method,
                    object $annot,
                ): void {
                    $route->setDefault('_controller', $class->getName().'::'.$method->getName());
                }
            },
        ]);

        $routes = $loader->load('priorized-host.yml');

        $this->assertSame(2, $routes->getPriority('important.cs'));
        $this->assertSame(2, $routes->getPriority('important.en'));
        $this->assertSame(1, $routes->getPriority('also_important'));
    }

    #[DataProvider('providePsr4ConfigFiles')]
    public function testImportAttributesWithPsr4Prefix(string $configFile)
    {
        $locator = new FileLocator(\dirname(__DIR__).'/Fixtures');
        new LoaderResolver([
            $loader = new YamlFileLoader($locator),
            new Psr4DirectoryLoader($locator),
            new class extends AttributeClassLoader {
                protected function configureRoute(Route $route, \ReflectionClass $class, \ReflectionMethod $method, object $attr): void
                {
                    $route->setDefault('_controller', $class->getName().'::'.$method->getName());
                }
            },
        ]);

        $route = $loader->load($configFile)->get('my_route');
        $this->assertSame('/my-prefix/my/route', $route->getPath());
        $this->assertSame(MyController::class.'::__invoke', $route->getDefault('_controller'));
    }

    public static function providePsr4ConfigFiles(): array
    {
        return [
            ['psr4-attributes.yaml'],
            ['psr4-controllers-redirection.yaml'],
        ];
    }

    public function testImportAttributesFromClass()
    {
        new LoaderResolver([
            $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__).'/Fixtures')),
            new class extends AttributeClassLoader {
                protected function configureRoute(Route $route, \ReflectionClass $class, \ReflectionMethod $method, object $attr): void
                {
                    $route->setDefault('_controller', $class->getName().'::'.$method->getName());
                }
            },
        ]);

        $route = $loader->load('class-attributes.yaml')->get('my_route');
        $this->assertSame('/my-prefix/my/route', $route->getPath());
        $this->assertSame(MyController::class.'::__invoke', $route->getDefault('_controller'));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    public function testSchemaAcceptsTheFilesTheLoaderAccepts()
    {
        $validator = new Validator(null, 100, false);
        $schema = json_decode(file_get_contents(\dirname(__DIR__, 2).'/Loader/schema/routing.schema.json'));
        $fixturesPath = \dirname(__DIR__).'/Fixtures';
        $failures = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fixturesPath, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!\in_array($file->getExtension(), ['yml', 'yaml'], true)) {
                continue;
            }

            $locator = new FileLocator($file->getPath());
            new LoaderResolver([
                $loader = new YamlFileLoader($locator, 'some-env'),
                new PhpFileLoader($locator),
                new DirectoryLoader($locator),
                new Psr4DirectoryLoader($locator),
                new TraceableAttributeClassLoader(),
            ]);

            set_error_handler(static fn (int $type, string $message) => throw new \ErrorException($message, 0, $type));
            try {
                $loader->load($file->getFilename());
            } catch (\Exception) {
                continue;
            } finally {
                restore_error_handler();
            }

            if (null === $data = Yaml::parseFile($file->getPathname(), Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_OBJECT_FOR_MAP)) {
                continue;
            }

            $result = $validator->validate(self::toJsonData($data), $schema);

            if (!$result->isValid()) {
                $failures[substr($file->getPathname(), \strlen($fixturesPath) + 1)] = (new ErrorFormatter())->format($result->error(), false);
            }
        }

        $this->assertSame([], $failures);
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[DataProvider('provideSchemaLocaleValues')]
    public function testSchemaLocaleValues(mixed $locale, bool $valid)
    {
        $schema = json_decode(file_get_contents(\dirname(__DIR__, 2).'/Loader/schema/routing.schema.json'));
        $validator = new Validator();

        $this->assertSame($valid, $validator->validate((object) ['health' => (object) ['path' => '/health', 'locale' => $locale]], $schema)->isValid());
        $this->assertSame($valid, $validator->validate((object) ['routes' => (object) ['resource' => 'routes.yml', 'locale' => $locale]], $schema)->isValid());
    }

    public static function provideSchemaLocaleValues(): iterable
    {
        yield ['fr', true];
        yield [null, true];
        yield [false, true];
        yield [true, false];
        yield [0, false];
    }

    #[RequiresMethod(Validator::class, 'validate')]
    public function testSchemaRejectsTheDeprecatedKeyOnRouteDefinitions()
    {
        $schema = json_decode(file_get_contents(\dirname(__DIR__, 2).'/Loader/schema/routing.schema.json'));
        $data = (object) ['blog_show' => (object) ['path' => '/blog/{slug}', 'deprecated' => (object) ['package' => 'acme/blog', 'version' => '1.2']]];

        $this->assertFalse((new Validator())->validate($data, $schema)->isValid());
    }

    public function testFileIsTrackedBeforeItIsRead()
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_routes_');
        file_put_contents($path, 'test: { path: /v1 }');
        $loader = new YamlFileLoader(new FileLocator());
        (new \ReflectionProperty($loader, 'yamlParser'))->setValue($loader, new class extends Parser {
            public function parseFile(string $filename, int $flags = 0): mixed
            {
                $result = parent::parseFile($filename, $flags);
                file_put_contents($filename, 'test: { path: /v2 }');

                return $result;
            }
        });

        try {
            $collection = $loader->load($path);

            $this->assertSame('/v1', $collection->get('test')->getPath());
            $this->assertFalse($collection->getResources()[0]->isFresh(filemtime($path)));
        } finally {
            unlink($path);
        }
    }

    private static function toJsonData(mixed $value): mixed
    {
        return match (true) {
            $value instanceof TaggedValue => self::toJsonData($value->getValue()),
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \stdClass => (object) array_map(self::toJsonData(...), (array) $value),
            \is_array($value) => array_map(self::toJsonData(...), $value),
            default => $value,
        };
    }
}
