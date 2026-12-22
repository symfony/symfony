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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Alias;
use Symfony\Component\Routing\Controller\RedirectController;
use Symfony\Component\Routing\Exception\LogicException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\Configurator\ImportConfigurator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\AbstractClassController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\ActionPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\AliasClassController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\AliasInvokableController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\AliasLocalizedRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\AliasRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\BazClass;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\DefaultValueController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\DeprecatedAliasCustomMessageRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\DeprecatedAliasRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\EncodingClass;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\ExplicitLocalizedActionPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\ExtendedRouteOnClassController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\ExtendedRouteOnMethodController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\GlobalDefaultsClass;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableLocalizedController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableMethodController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableMethodWithEnvController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedActionPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedMethodActionControllers;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedPrefixLocalizedActionController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedPrefixMissingLocaleActionController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedPrefixMissingRouteLocaleActionController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedPrefixWithRouteWithoutLocale;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\MethodActionControllers;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\MethodsAndSchemes;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\MissingRouteNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\MultipleDeprecatedAliasRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\NothingButNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\PrefixedActionLocalizedRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\PrefixedActionPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\QueryRequirementsController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromConstrainedRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromInvokableController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromInvokableWithReusedRouteNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromLocaleController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromOnClassController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromUtf8Controller;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithAliasNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithCatchAllRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithConstrainedHostPlaceholderInPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithDuplicateNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithFallbackPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithFirewallController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithHostController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithHostDefaultController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithHostPlaceholderInPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithInlineDefaultController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithLaterLocalizedRouteNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithLocalePlaceholderController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithLocalizedRouteNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithMappedRoutePlaceholderController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithMissingQueryParamInPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithOptionalPlaceholderController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithOptionsController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithoutQueryParamsController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithoutRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithPlaceholderMappedToRouteController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithPreviouslyUsedNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithPriorityController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithQueryParamInPathController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithQueryParamNamedLikeAVariableController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithQueryRequirementController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithRequirementController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithReusedRouteNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithRoutePlaceholderController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithRoutePlaceholderInAnotherEnvController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithRoutePlaceholderInHostController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithSeveralRoutesController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithSeveralRoutesInAnotherEnvController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RedirectFromWithUsedNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RequirementsWithoutPlaceholderNameController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RouteWithEnv;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\RouteWithPrefixController;
use Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\Utf8ActionControllers;
use Symfony\Component\Routing\Tests\Fixtures\TraceableAttributeClassLoader;

class AttributeClassLoaderTest extends TestCase
{
    protected TraceableAttributeClassLoader $loader;

    protected function setUp(?string $env = null): void
    {
        $this->loader = new TraceableAttributeClassLoader($env);
    }

    public function testGetResolver()
    {
        $this->expectException(LogicException::class);

        $loader = new TraceableAttributeClassLoader();
        $loader->getResolver();
    }

    #[DataProvider('provideTestSupportsChecksResource')]
    public function testSupportsChecksResource($resource, $expectedSupports)
    {
        $this->assertSame($expectedSupports, $this->loader->supports($resource), '->supports() returns true if the resource is loadable');
    }

    public static function provideTestSupportsChecksResource(): array
    {
        return [
            ['class', true],
            ['\fully\qualified\class\name', true],
            ['namespaced\class\without\leading\slash', true],
            ['ÿClassWithLegalSpecialCharacters', true],
            ['5', false],
            ['foo.foo', false],
            [null, false],
        ];
    }

    public function testSupportsChecksTypeIfSpecified()
    {
        $this->assertTrue($this->loader->supports('class', 'attribute'), '->supports() checks the resource type if specified');
        $this->assertFalse($this->loader->supports('class', 'foo'), '->supports() checks the resource type if specified');
    }

    public function testSimplePathRoute()
    {
        $routes = $this->loader->load(ActionPathController::class);
        $this->assertCount(1, $routes);
        $this->assertEquals('/path', $routes->get('action')->getPath());
        $this->assertEquals(new Alias('action'), $routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\ActionPathController::action'));
    }

    public function testRequirementsWithoutPlaceholderName()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A placeholder name must be a string (0 given). Did you forget to specify the placeholder key for the requirement "foo"');

        $this->loader->load(RequirementsWithoutPlaceholderNameController::class);
    }

    public function testInvokableControllerLoader()
    {
        $routes = $this->loader->load(InvokableController::class);
        $this->assertCount(1, $routes);
        $this->assertEquals('/here', $routes->get('lol')->getPath());
        $this->assertEquals(['GET', 'POST'], $routes->get('lol')->getMethods());
        $this->assertEquals(['https'], $routes->get('lol')->getSchemes());
        $this->assertEquals(new Alias('lol'), $routes->getAlias(InvokableController::class));
        $this->assertEquals(new Alias('lol'), $routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableController::__invoke'));
    }

    public function testInvokableFQCNAliasConflictController()
    {
        $routes = $this->loader->load('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableFQCNAliasConflictController');
        $this->assertCount(1, $routes);
        $this->assertEquals('/foobarccc', $routes->get('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableFQCNAliasConflictController')->getPath());
        $this->assertNull($routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableFQCNAliasConflictController'));
        $this->assertEquals(new Alias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableFQCNAliasConflictController'), $routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableFQCNAliasConflictController::__invoke'));
    }

    public function testInvokableMethodControllerLoader()
    {
        $routes = $this->loader->load(InvokableMethodController::class);
        $this->assertCount(1, $routes);
        $this->assertEquals('/here', $routes->get('lol')->getPath());
        $this->assertEquals(['GET', 'POST'], $routes->get('lol')->getMethods());
        $this->assertEquals(['https'], $routes->get('lol')->getSchemes());
        $this->assertEquals(new Alias('lol'), $routes->getAlias(InvokableMethodController::class));
        $this->assertEquals(new Alias('lol'), $routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\InvokableMethodController::__invoke'));
    }

    public function testInvokableMethodControllerExcludedByEnv()
    {
        $routes = $this->loader->load(InvokableMethodWithEnvController::class);
        $this->assertCount(1, $routes);
        $this->assertSame('/show', $routes->get('show')->getPath());
        $this->assertEquals(new Alias('show'), $routes->getAlias(InvokableMethodWithEnvController::class.'::show'));
        $this->assertNull($routes->getAlias(InvokableMethodWithEnvController::class));
        $this->assertNull($routes->getAlias(InvokableMethodWithEnvController::class.'::__invoke'));
    }

    public function testInvokableLocalizedControllerLoading()
    {
        $routes = $this->loader->load(InvokableLocalizedController::class);
        $this->assertCount(2, $routes);
        $this->assertEquals('/here', $routes->get('action.en')->getPath());
        $this->assertEquals('/hier', $routes->get('action.nl')->getPath());
    }

    public function testLocalizedPathRoutes()
    {
        $routes = $this->loader->load(LocalizedActionPathController::class);
        $this->assertCount(2, $routes);
        $this->assertEquals('/path', $routes->get('action.en')->getPath());
        $this->assertEquals('/pad', $routes->get('action.nl')->getPath());

        $this->assertEquals('nl', $routes->get('action.nl')->getRequirement('_locale'));
        $this->assertEquals('en', $routes->get('action.en')->getRequirement('_locale'));
    }

    public function testLocalizedPathRoutesWithExplicitPathPropety()
    {
        $routes = $this->loader->load(ExplicitLocalizedActionPathController::class);
        $this->assertCount(2, $routes);
        $this->assertEquals('/path', $routes->get('action.en')->getPath());
        $this->assertEquals('/pad', $routes->get('action.nl')->getPath());
    }

    public function testDefaultValuesForMethods()
    {
        $routes = $this->loader->load(DefaultValueController::class);
        $this->assertCount(7, $routes);
        $this->assertEquals('/{default}/path', $routes->get('action')->getPath());
        $this->assertEquals('value', $routes->get('action')->getDefault('default'));
        $this->assertEquals('Symfony', $routes->get('hello_with_default')->getDefault('name'));
        $this->assertEquals('World', $routes->get('hello_without_default')->getDefault('name'));
        $this->assertEquals('diamonds', $routes->get('string_enum_action')->getDefault('default'));
        $this->assertArrayHasKey('libelle', $routes->get('defaultMappedParam_default')->getDefaults());
        $this->assertNull($routes->get('defaultMappedParam_default')->getDefault('libelle'));
        $this->assertArrayHasKey('barLibelle', $routes->get('defaultAdvancedMappedParam_default')->getDefaults());
        $this->assertNull($routes->get('defaultAdvancedMappedParam_default')->getDefault('barLibelle'));
        $this->assertEquals(20, $routes->get('int_enum_action')->getDefault('default'));
    }

    public function testMethodActionControllers()
    {
        $routes = $this->loader->load(MethodActionControllers::class);
        $this->assertSame(['put', 'post'], array_keys($routes->all()));
        $this->assertEquals('/the/path', $routes->get('put')->getPath());
        $this->assertEquals('/the/path', $routes->get('post')->getPath());
        $this->assertEquals(new Alias('post'), $routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\MethodActionControllers::post'));
        $this->assertEquals(new Alias('put'), $routes->getAlias('Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\MethodActionControllers::put'));
    }

    public function testInvokableClassRouteLoadWithMethodAttribute()
    {
        $routes = $this->loader->load(LocalizedMethodActionControllers::class);
        $this->assertCount(4, $routes);
        $this->assertEquals('/the/path', $routes->get('put.en')->getPath());
        $this->assertEquals('/the/path', $routes->get('post.en')->getPath());
    }

    public function testGlobalDefaultsRoutesLoadWithAttribute()
    {
        $routes = $this->loader->load(GlobalDefaultsClass::class);
        $this->assertCount(4, $routes);

        $specificLocaleRoute = $routes->get('specific_locale');

        $this->assertSame('/defaults/specific-locale', $specificLocaleRoute->getPath());
        $this->assertSame('s_locale', $specificLocaleRoute->getDefault('_locale'));
        $this->assertSame('g_format', $specificLocaleRoute->getDefault('_format'));

        $specificFormatRoute = $routes->get('specific_format');

        $this->assertSame('/defaults/specific-format', $specificFormatRoute->getPath());
        $this->assertSame('g_locale', $specificFormatRoute->getDefault('_locale'));
        $this->assertSame('s_format', $specificFormatRoute->getDefault('_format'));

        $this->assertSame(['GET'], $routes->get('redundant_method')->getMethods());
        $this->assertSame(['https'], $routes->get('redundant_scheme')->getSchemes());
    }

    public function testUtf8RoutesLoadWithAttribute()
    {
        $routes = $this->loader->load(Utf8ActionControllers::class);
        $this->assertSame(['one', 'two'], array_keys($routes->all()));
        $this->assertTrue($routes->get('one')->getOption('utf8'), 'The route must accept utf8');
        $this->assertFalse($routes->get('two')->getOption('utf8'), 'The route must not accept utf8');
    }

    public function testRouteWithPathWithPrefix()
    {
        $routes = $this->loader->load(PrefixedActionPathController::class);
        $this->assertCount(1, $routes);
        $route = $routes->get('action');
        $this->assertEquals('/prefix/path', $route->getPath());
        $this->assertEquals('lol=fun', $route->getCondition());
        $this->assertEquals('frankdejonge.nl', $route->getHost());
    }

    public function testLocalizedRouteWithPathWithPrefix()
    {
        $routes = $this->loader->load(PrefixedActionLocalizedRouteController::class);
        $this->assertCount(2, $routes);
        $this->assertEquals('/prefix/path', $routes->get('action.en')->getPath());
        $this->assertEquals('/prefix/pad', $routes->get('action.nl')->getPath());
    }

    public function testLocalizedPrefixLocalizedRoute()
    {
        $routes = $this->loader->load(LocalizedPrefixLocalizedActionController::class);
        $this->assertCount(2, $routes);
        $this->assertEquals('/nl/actie', $routes->get('action.nl')->getPath());
        $this->assertEquals('/en/action', $routes->get('action.en')->getPath());
    }

    public function testInvokableClassMultipleRouteLoad()
    {
        $routeCollection = $this->loader->load(BazClass::class);
        $route = $routeCollection->get('route1');

        $this->assertSame('/1', $route->getPath(), '->load preserves class route path');
        $this->assertSame(['https'], $route->getSchemes(), '->load preserves class route schemes');
        $this->assertSame(['GET'], $route->getMethods(), '->load preserves class route methods');

        $route = $routeCollection->get('route2');

        $this->assertSame('/2', $route->getPath(), '->load preserves class route path');
        $this->assertEquals(['https'], $route->getSchemes(), '->load preserves class route schemes');
        $this->assertEquals(['GET'], $route->getMethods(), '->load preserves class route methods');
    }

    public function testMissingPrefixLocale()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Route to "action" with locale "en" is missing a corresponding prefix in class "Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedPrefixMissingLocaleActionController".');
        $this->loader->load(LocalizedPrefixMissingLocaleActionController::class);
    }

    public function testMissingRouteLocale()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Route to "Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\LocalizedPrefixMissingRouteLocaleActionController::action" is missing paths for locale(s) "en".');
        $this->loader->load(LocalizedPrefixMissingRouteLocaleActionController::class);
    }

    public function testRouteWithoutName()
    {
        $routes = $this->loader->load(MissingRouteNameController::class)->all();
        $this->assertCount(1, $routes);
        $this->assertEquals('/path', reset($routes)->getPath());
    }

    public function testNothingButName()
    {
        $routes = $this->loader->load(NothingButNameController::class)->all();
        $this->assertCount(1, $routes);
        $this->assertEquals('/', reset($routes)->getPath());
    }

    public function testNonExistingClass()
    {
        $this->expectException(\LogicException::class);
        $this->loader->load('ClassThatDoesNotExist');
    }

    public function testLoadingAbstractClass()
    {
        $this->expectException(\LogicException::class);
        $this->loader->load(AbstractClassController::class);
    }

    public function testLocalizedPrefixWithoutRouteLocale()
    {
        $routes = $this->loader->load(LocalizedPrefixWithRouteWithoutLocale::class);
        $this->assertCount(2, $routes);
        $this->assertEquals('/en/suffix', $routes->get('action.en')->getPath());
        $this->assertEquals('/nl/suffix', $routes->get('action.nl')->getPath());
    }

    public function testLoadingRouteWithPrefix()
    {
        $routes = $this->loader->load(RouteWithPrefixController::class);
        $this->assertCount(1, $routes);
        $this->assertEquals('/prefix/path', $routes->get('action')->getPath());
    }

    public function testWhenEnv()
    {
        $routes = $this->loader->load(RouteWithEnv::class);
        $this->assertCount(0, $routes);

        $this->setUp('some-env');
        $routes = $this->loader->load(RouteWithEnv::class);
        $this->assertCount(3, $routes);
        $this->assertSame('/path', $routes->get('action')->getPath());
        $this->assertSame('/path4', $routes->get('action4')->getPath());
        $this->assertSame('/path5', $routes->get('action5')->getPath());
    }

    public function testQueryRequirements()
    {
        $routes = $this->loader->load(QueryRequirementsController::class);

        $this->assertSame(['_query[app]' => 'legacy', '_query[page]' => 'products'], $routes->get('products')->getRequirements());
        $this->assertSame(['_query[app]' => 'legacy'], $routes->get('home')->getRequirements());
        $this->assertSame(['_query[app]' => 'modern', '_query[page]' => 'products'], $routes->get('modern_products')->getRequirements());
    }

    public function testMethodsAndSchemes()
    {
        $routes = $this->loader->load(MethodsAndSchemes::class);

        $this->assertSame(['GET', 'POST'], $routes->get('array_many')->getMethods());
        $this->assertSame(['http', 'https'], $routes->get('array_many')->getSchemes());
        $this->assertSame(['GET'], $routes->get('array_one')->getMethods());
        $this->assertSame(['http'], $routes->get('array_one')->getSchemes());
        $this->assertSame(['POST'], $routes->get('string')->getMethods());
        $this->assertSame(['https'], $routes->get('string')->getSchemes());
    }

    public function testLoadingExtendedRouteOnClass()
    {
        $routes = $this->loader->load(ExtendedRouteOnClassController::class);
        $this->assertCount(1, $routes);
        $this->assertSame('/{section}/class-level/method-level', $routes->get('action')->getPath());
        $this->assertSame(['section' => 'foo'], $routes->get('action')->getDefaults());
    }

    public function testLoadingExtendedRouteOnMethod()
    {
        $routes = $this->loader->load(ExtendedRouteOnMethodController::class);
        $this->assertCount(1, $routes);
        $this->assertSame('/{section}/method-level', $routes->get('action')->getPath());
        $this->assertSame(['section' => 'foo'], $routes->get('action')->getDefaults());
    }

    public function testDefaultRouteName()
    {
        $routeCollection = $this->loader->load(EncodingClass::class);
        $defaultName = array_keys($routeCollection->all())[0];

        $this->assertSame('symfony_component_routing_tests_fixtures_attributefixtures_encodingclass_routeàction', $defaultName);
    }

    public function testAliasesOnMethod()
    {
        $routes = $this->loader->load(AliasRouteController::class);
        $route = $routes->get('action_with_alias');
        $this->assertCount(1, $routes);
        $this->assertSame('/path', $route->getPath());
        $this->assertEquals(new Alias('action_with_alias'), $routes->getAlias('alias'));
        $this->assertEquals(new Alias('action_with_alias'), $routes->getAlias('completely_different_name'));
    }

    public function testLocalizedRouteWithAliases()
    {
        $routes = $this->loader->load(AliasLocalizedRouteController::class);
        $this->assertCount(2, $routes);

        $routeNl = $routes->get('localized_route.nl_NL');
        $routeFr = $routes->get('localized_route.fr_FR');

        $this->assertSame('/nl/localized', $routeNl->getPath());
        $this->assertSame('/fr/localized', $routeFr->getPath());

        $this->assertNull($routes->getAlias('localized_alias'));
        $this->assertEquals(new Alias('localized_route.nl_NL'), $routes->getAlias('localized_alias.nl_NL'));
        $this->assertEquals(new Alias('localized_route.fr_FR'), $routes->getAlias('localized_alias.fr_FR'));
    }

    public function testThrowsWithAliasesOnClass()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Route aliases cannot be used on non-invokable class "Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures\AliasClassController".');

        $this->loader->load(AliasClassController::class);
    }

    public function testAliasesOnInvokableClass()
    {
        $routes = $this->loader->load(AliasInvokableController::class);
        $route = $routes->get('invokable_path');
        $this->assertCount(1, $routes);
        $this->assertSame('/path', $route->getPath());
        $this->assertEquals(new Alias('invokable_path'), $routes->getAlias('alias'));
        $this->assertEquals(new Alias('invokable_path'), $routes->getAlias('completely_different_name'));
    }

    public function testDeprecatedAlias()
    {
        $routes = $this->loader->load(DeprecatedAliasRouteController::class);
        $route = $routes->get('action_with_deprecated_alias');
        $expected = (new Alias('action_with_deprecated_alias'))
            ->setDeprecated(
                'MyBundleFixture',
                '1.0',
                'The "%alias_id%" route alias is deprecated. You should stop using it, as it will be removed in the future.'
            );
        $actual = $routes->getAlias('my_other_alias_deprecated');
        $this->assertCount(1, $routes);
        $this->assertSame('/path', $route->getPath());
        $this->assertEquals($expected, $actual);
    }

    public function testDeprecatedAliasWithCustomMessage()
    {
        $routes = $this->loader->load(DeprecatedAliasCustomMessageRouteController::class);
        $route = $routes->get('action_with_deprecated_alias');
        $expected = (new Alias('action_with_deprecated_alias'))
            ->setDeprecated(
                'MyBundleFixture',
                '1.0',
                '%alias_id% alias is deprecated.'
            );
        $actual = $routes->getAlias('my_other_alias_deprecated');
        $this->assertCount(1, $routes);
        $this->assertSame('/path', $route->getPath());
        $this->assertEquals($expected, $actual);
    }

    public function testMultipleDeprecatedAlias()
    {
        $routes = $this->loader->load(MultipleDeprecatedAliasRouteController::class);
        $route = $routes->get('action_with_multiple_deprecated_alias');
        $this->assertCount(1, $routes);
        $this->assertSame('/path', $route->getPath());

        $dataset = [
            'my_first_alias_deprecated' => [
                'package' => 'MyFirstBundleFixture',
                'version' => '1.0',
            ],
            'my_second_alias_deprecated' => [
                'package' => 'MySecondBundleFixture',
                'version' => '2.0',
            ],
            'my_third_alias_deprecated' => [
                'package' => 'SurprisedThirdBundleFixture',
                'version' => '3.0',
            ],
        ];

        foreach ($dataset as $aliasName => $aliasData) {
            $expected = (new Alias('action_with_multiple_deprecated_alias'))
                ->setDeprecated(
                    $aliasData['package'],
                    $aliasData['version'],
                    'The "%alias_id%" route alias is deprecated. You should stop using it, as it will be removed in the future.'
                );
            $actual = $routes->getAlias($aliasName);
            $this->assertEquals($expected, $actual);
        }
    }

    public function testRedirectFrom()
    {
        $routes = $this->loader->load(RedirectFromController::class);

        $this->assertCount(6, $routes);
        $this->assertSame('/blog/{slug}', $routes->get('blog_show')->getPath());
        $this->assertEquals(new Alias('blog_show'), $routes->getAlias(RedirectFromController::class.'::show'));

        $this->assertSame('/articles/{slug}', $routes->get('blog_show_redirect')->getPath());
        $this->assertSame([
            '_controller' => RedirectController::class.'::redirectAction',
            'route' => 'blog_show',
            'permanent' => true,
            'keepQueryParams' => true,
        ], $routes->get('blog_show_redirect')->getDefaults());

        $this->assertSame('/posts/{slug}', $routes->get('blog_show_redirect_1')->getPath());
        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'blog_show'], $routes->get('blog_show_redirect_1')->getDefaults());

        $this->assertSame('/about-us', $routes->get('blog_about_redirect')->getPath());
        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'blog_about'], $routes->get('blog_about_redirect')->getDefaults());
    }

    public function testRedirectFromFollowsTheEnvOfItsRoute()
    {
        $this->assertNull($this->loader->load(RedirectFromController::class)->get('blog_drafts_redirect'));

        $this->setUp('dev');
        $route = $this->loader->load(RedirectFromController::class)->get('blog_drafts_redirect');

        $this->assertSame('/unpublished', $route->getPath());
        $this->assertSame('blog_drafts', $route->getDefault('route'));
    }

    public function testRedirectFromOnInvokableClass()
    {
        $routes = $this->loader->load(RedirectFromInvokableController::class);

        $this->assertCount(2, $routes);
        $this->assertSame('/contact-us', $routes->get('contact_redirect')->getPath());
        $this->assertSame('contact', $routes->get('contact_redirect')->getDefault('route'));
        $this->assertEquals(new Alias('contact'), $routes->getAlias(RedirectFromInvokableController::class));
    }

    public function testRedirectFromDoesNotTakeTheAliasesOfItsInvokableClass()
    {
        $routes = $this->loader->load(RedirectFromInvokableWithReusedRouteNameController::class);

        $this->assertEquals(new Alias('contact'), $routes->getAlias(RedirectFromInvokableWithReusedRouteNameController::class));
        $this->assertEquals(new Alias('contact'), $routes->getAlias(RedirectFromInvokableWithReusedRouteNameController::class.'::__invoke'));
    }

    public function testRedirectFromFollowsTheNamePrefixOfItsImport()
    {
        $routes = $this->loader->load(RedirectFromController::class);
        $routes->addNamePrefix('app_');

        $this->assertSame('app_blog_show', $routes->get('app_blog_show_redirect')->getDefault('route'));
        $this->assertSame('app_blog_about', $routes->get('app_blog_about_redirect')->getDefault('route'));
    }

    public function testRedirectFromCopiesTheUtf8OptionOfItsRoute()
    {
        $routes = $this->loader->load(RedirectFromUtf8Controller::class);

        $this->assertTrue($routes->get('cafe_redirect')->getOption('utf8'));
        $this->assertSame('{^/vieux\-café$}sDu', $routes->get('cafe_redirect')->compile()->getRegex());
        $this->assertNull($routes->get('tea_redirect')->getOption('utf8'));
    }

    public function testRedirectFromCopiesItsRoute()
    {
        $route = $this->loader->load(RedirectFromConstrainedRouteController::class)->get('item_redirect');

        $this->assertSame('/old-item/{id}', $route->getPath());
        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'item'], $route->getDefaults());
        $this->assertSame('{tenant}.example.com', $route->getHost());
        $this->assertSame(['id' => '\d+'], $route->getRequirements());
        $this->assertSame('bar', $route->getOption('foo'));
        $this->assertSame(['GET'], $route->getMethods());
        $this->assertSame(['https'], $route->getSchemes());
        $this->assertSame("request.headers.get('User-Agent') matches '/firefox/i'", $route->getCondition());
    }

    public function testRedirectFromKeepsTheInlineDefaultsOfItsPath()
    {
        $route = $this->loader->load(RedirectFromWithInlineDefaultController::class)->get('blog_redirect');

        $this->assertSame('/old-blog/{page}', $route->getPath());
        $this->assertSame('1', $route->getDefault('page'));
        $this->assertSame('\d+', $route->getRequirement('page'));
    }

    public function testRedirectFromGetsTheDefaultsOfTheVariablesOfItsRoute()
    {
        $routes = $this->loader->load(RedirectFromWithOptionalPlaceholderController::class);

        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'blog_list', 'page' => 1], $routes->get('blog_list_redirect')->getDefaults());
        $this->assertSame('2', $routes->get('blog_list_redirect_1')->getDefault('page'));
        $this->assertNull($routes->get('blog_list_redirect_2')->getDefault('page'));
    }

    public function testRedirectFromGetsTheDefaultsOfTheVariablesOfItsHost()
    {
        $routes = $this->loader->load(RedirectFromWithHostDefaultController::class);

        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'new', 'tenant' => 'www'], $routes->get('new_redirect')->getDefaults());
        $this->assertSame('http://www.example.com/old', (new UrlGenerator($routes, new RequestContext()))->generate('new_redirect', [], UrlGenerator::ABSOLUTE_URL));
    }

    public function testRedirectFromGetsThePriorityOfItsRoute()
    {
        $routes = $this->loader->load(RedirectFromWithPriorityController::class);

        $this->assertSame(2, $routes->getPriority('blog_list_redirect'));
    }

    public function testRedirectFromComesRightAfterItsRoute()
    {
        $routes = $this->loader->load(RedirectFromWithCatchAllRouteController::class);

        $this->assertSame(['blog_index', 'blog_index_redirect', 'blog_show'], array_keys($routes->all()));
    }

    public function testRedirectFromGetsTheFirewallOfItsRoute()
    {
        $route = $this->loader->load(RedirectFromWithFirewallController::class)->get('api_orders_redirect');

        $this->assertSame('api', $route->getDefault('_firewall'));
        $this->assertTrue($route->getDefault('_stateless'));
    }

    public function testRedirectFromIgnoresTheMappingOfItsPath()
    {
        $route = $this->loader->load(RedirectFromWithPlaceholderMappedToRouteController::class)->get('route_show_redirect');

        $this->assertSame('/old-routes/{slug}', $route->getPath());
        $this->assertArrayNotHasKey('_route_mapping', $route->getDefaults());
    }

    public function testRedirectFromAcceptsTheLocalesOfItsRoute()
    {
        $routes = $this->loader->load(RedirectFromWithLocalePlaceholderController::class);
        $route = $routes->get('about_redirect');

        $this->assertSame('/{_locale}/about-us', $route->getPath());
        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'about'], $route->getDefaults());
        $this->assertSame('en|fr', $route->getRequirement('_locale'));
        $this->assertSame('en', $routes->get('about.en')->getRequirement('_locale'));
        $this->assertSame(['_locale' => 'en', '_canonical_route' => 'about'], $routes->get('about.en')->getDefaults());
    }

    public function testRedirectFromAcceptsAnyLocaleWhenItsRouteHasAFallbackPath()
    {
        $route = $this->loader->load(RedirectFromWithFallbackPathController::class)->get('about_us_redirect');

        $this->assertNull($route->getRequirement('_locale'));
    }

    public function testRedirectFromIgnoresTheLocaleWhenItsRouteHasAFallbackPath()
    {
        $routes = $this->loader->load(RedirectFromWithFallbackPathController::class);

        $this->assertSame(['_locale'], $routes->get('about_us_redirect')->getDefault('ignoreAttributes'));
        $this->assertSame(['ref', '_locale'], $routes->get('about_us_redirect_1')->getDefault('ignoreAttributes'));
        $this->assertSame(['_locale'], $routes->get('about_us_redirect_2')->getDefault('ignoreAttributes'));
    }

    public function testRedirectFromIgnoresTheLocaleWhenTheUrlGeneratorCannotUseIt()
    {
        $routes = $this->loader->load(RedirectFromLocaleController::class);

        $this->assertSame(['_locale'], $routes->get('about_redirect')->getDefault('ignoreAttributes'));
        $this->assertSame(['_locale'], $routes->get('privacy_redirect')->getDefault('ignoreAttributes'));
        $this->assertNull($routes->get('terms_redirect')->getDefault('ignoreAttributes'));
    }

    public function testRedirectFromPassesItsOptions()
    {
        $route = $this->loader->load(RedirectFromWithOptionsController::class)->get('items_redirect');

        $this->assertSame(['_controller' => RedirectController::class.'::redirectAction', 'route' => 'items', 'ignoreAttributes' => true, 'keepRequestMethod' => true], $route->getDefaults());
    }

    #[DataProvider('provideRedirectFromRequests')]
    public function testRedirectFromRedirectsToItsRoute(string $class, string $uri, string $location)
    {
        $this->assertSame($location, $this->redirectFrom($class, $uri)->headers->get('Location'));
    }

    public static function provideRedirectFromRequests(): iterable
    {
        yield 'on the host of its route' => [RedirectFromWithHostController::class, 'http://acme.example.com/old', 'http://acme.example.com/new'];
        yield 'on another host than the default of its route' => [RedirectFromWithHostDefaultController::class, 'http://acme.example.com/old', 'http://acme.example.com/new'];
        yield 'with a value accepted by its route' => [RedirectFromWithRequirementController::class, 'http://localhost/old-item/42', 'http://localhost/item/42'];
        yield 'with a query parameter required by its route' => [RedirectFromWithQueryRequirementController::class, 'http://localhost/old-orders?format=xlsx', 'http://localhost/orders?format=xlsx'];
        yield 'with a locale of its route' => [RedirectFromWithLocalePlaceholderController::class, 'http://localhost/fr/about-us', 'http://localhost/a-propos'];
        yield 'with a default of its route' => [RedirectFromWithOptionalPlaceholderController::class, 'http://localhost/old-blog', 'http://localhost/blog'];
        yield 'with a default of its own' => [RedirectFromWithOptionalPlaceholderController::class, 'http://localhost/older-blog', 'http://localhost/blog/2'];
        yield 'with a query parameter of its route in the path' => [RedirectFromWithQueryParamInPathController::class, 'http://localhost/old-orders/xlsx', 'http://localhost/orders?format=xlsx'];
        yield 'with a query parameter of its route in the path and another in the query string' => [RedirectFromWithQueryParamInPathController::class, 'http://localhost/old-invoices/csv?year=2026', 'http://localhost/invoices?year=2026&format=csv'];
        yield 'with a locale that its route requires in the query string' => [RedirectFromWithQueryParamInPathController::class, 'http://localhost/fr/old-help', 'http://localhost/help?_locale=fr'];
        yield 'with a query parameter for a variable of its route' => [RedirectFromWithOptionalPlaceholderController::class, 'http://localhost/blog-archive?page=3', 'http://localhost/blog/3'];
        yield 'with the priority of its route' => [RedirectFromWithPriorityController::class, 'http://localhost/blog/all', 'http://localhost/blog/list'];
        yield 'with the firewall of its route' => [RedirectFromWithFirewallController::class, 'http://localhost/api/v1/orders', 'http://localhost/api/v2/orders'];
        yield 'before the later routes of its class' => [RedirectFromWithCatchAllRouteController::class, 'http://localhost/blog/archive', 'http://localhost/blog'];
        yield 'with a route that reuses the name of another one' => [RedirectFromWithReusedRouteNameController::class, 'http://localhost/old-items', 'http://localhost/v2/items'];
        yield 'with a locale of a route with a fallback path' => [RedirectFromWithFallbackPathController::class, 'http://localhost/nl/company', 'http://localhost/over-ons'];
        yield 'without its ignored attributes' => [RedirectFromWithFallbackPathController::class, 'http://localhost/nl/company-info?ref=newsletter&tab=team', 'http://localhost/over-ons?tab=team'];
        yield 'with another locale of a route with a fallback path' => [RedirectFromWithFallbackPathController::class, 'http://localhost/de/company', 'http://localhost/about-us'];
        yield 'with a locale that its route does not have' => [RedirectFromLocaleController::class, 'http://localhost/fr/privacy-policy', 'http://localhost/privacy'];
        yield 'with a locale for the placeholder of its route' => [RedirectFromLocaleController::class, 'http://localhost/fr/conditions', 'http://localhost/fr/terms'];
        yield 'with an unknown locale in the query' => [RedirectFromLocaleController::class, 'http://localhost/about-us?_locale=xx', 'http://localhost/about'];
        yield 'with a locale in the query of a route without locale' => [RedirectFromController::class, 'http://localhost/articles/hello?_locale=fr', 'http://localhost/blog/hello?_locale=fr'];
    }

    #[DataProvider('provideRedirectFromRequestsWithoutLocaleListener')]
    public function testRedirectFromDoesNotNeedTheLocaleListener(string $class, string|array|null $prefix, string $uri, string $location)
    {
        $this->assertSame($location, $this->redirectFrom($class, $uri, $prefix, false)->headers->get('Location'));
    }

    public static function provideRedirectFromRequestsWithoutLocaleListener(): iterable
    {
        yield 'with a locale of its route' => [RedirectFromWithLocalePlaceholderController::class, null, 'http://localhost/fr/about-us', 'http://localhost/a-propos'];
        yield 'with a locale for the placeholder of its route' => [RedirectFromLocaleController::class, null, 'http://localhost/fr/conditions', 'http://localhost/fr/terms'];
        yield 'imported with a locale prefix' => [RedirectFromController::class, '/{_locale}', 'http://localhost/fr/posts/hello', 'http://localhost/fr/blog/hello'];
        yield 'imported with a localized prefix' => [RedirectFromController::class, ['en' => '/en', 'fr' => '/fr'], 'http://localhost/fr/posts/hello', 'http://localhost/fr/blog/hello'];
        yield 'to a localized route imported with a localized prefix' => [RedirectFromController::class, ['en' => '/en', 'fr' => '/fr'], 'http://localhost/fr/about-us', 'http://localhost/fr/blog/a-propos'];
    }

    #[DataProvider('provideRedirectFromRequestsRejectedByItsRoute')]
    public function testRedirectFromDoesNotMatchWhatItsRouteRejects(string $class, string $uri)
    {
        $this->expectException(ResourceNotFoundException::class);

        $this->redirectFrom($class, $uri);
    }

    public static function provideRedirectFromRequestsRejectedByItsRoute(): iterable
    {
        yield 'on another host' => [RedirectFromWithHostController::class, 'http://localhost/old'];
        yield 'with a value rejected by its route' => [RedirectFromWithRequirementController::class, 'http://localhost/old-item/abc'];
        yield 'without a query parameter required by its route' => [RedirectFromWithQueryRequirementController::class, 'http://localhost/old-orders'];
        yield 'with a query parameter rejected by its route' => [RedirectFromWithQueryRequirementController::class, 'http://localhost/old-orders?format=pdf'];
        yield 'with a query parameter of its route rejected in the path' => [RedirectFromWithQueryParamInPathController::class, 'http://localhost/old-orders/pdf'];
        yield 'with a query parameter of its route rejected by the requirement of the path' => [RedirectFromWithQueryParamInPathController::class, 'http://localhost/old-reports/csv'];
        yield 'with a query parameter of its route in the path but not the other' => [RedirectFromWithQueryParamInPathController::class, 'http://localhost/old-invoices/csv'];
        yield 'with another locale' => [RedirectFromWithLocalePlaceholderController::class, 'http://localhost/de/about-us'];
        yield 'with an empty locale' => [RedirectFromWithFallbackPathController::class, 'http://localhost//company'];
    }

    public function testRedirectFromWithName()
    {
        $routes = $this->loader->load(RedirectFromWithNameController::class);

        $this->assertCount(3, $routes);
        $this->assertSame('/articles/{slug}', $routes->get('blog_show_articles')->getPath());
        $this->assertSame('blog_show', $routes->get('blog_show_articles')->getDefault('route'));
        $this->assertSame('/posts/{slug}', $routes->get('blog_show_redirect')->getPath());
        $this->assertSame('blog_show', $routes->get('blog_show_redirect')->getDefault('route'));
    }

    #[DataProvider('provideInvalidRedirectFrom')]
    public function testInvalidRedirectFrom(string $class, string $message)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->loader->load($class);
    }

    public static function provideInvalidRedirectFrom(): iterable
    {
        yield 'without route' => [
            RedirectFromWithoutRouteController::class,
            'The #[RedirectFrom] attribute requires a single #[Route] attribute on "'.RedirectFromWithoutRouteController::class.'::action()".',
        ];

        yield 'with several routes' => [
            RedirectFromWithSeveralRoutesController::class,
            'The #[RedirectFrom] attribute requires a single #[Route] attribute on "'.RedirectFromWithSeveralRoutesController::class.'::action()".',
        ];

        yield 'with several routes of another env' => [
            RedirectFromWithSeveralRoutesInAnotherEnvController::class,
            'The #[RedirectFrom] attribute requires a single #[Route] attribute on "'.RedirectFromWithSeveralRoutesInAnotherEnvController::class.'::action()".',
        ];

        yield 'on a class that defines no route' => [
            RedirectFromOnClassController::class,
            'The #[RedirectFrom] attribute of class "'.RedirectFromOnClassController::class.'" must be moved to the method that defines the route to redirect to.',
        ];

        yield 'with a route placeholder' => [
            RedirectFromWithRoutePlaceholderController::class,
            'The path "/go/{route}" of the #[RedirectFrom] attribute on "'.RedirectFromWithRoutePlaceholderController::class.'::action()" must not contain a "{route}" placeholder.',
        ];

        yield 'with a mapped route placeholder' => [
            RedirectFromWithMappedRoutePlaceholderController::class,
            'The path "/go/{route:foo}" of the #[RedirectFrom] attribute on "'.RedirectFromWithMappedRoutePlaceholderController::class.'::action()" must not contain a "{route}" placeholder.',
        ];

        yield 'with a route placeholder on a route of another env' => [
            RedirectFromWithRoutePlaceholderInAnotherEnvController::class,
            'The path "/go/{route}" of the #[RedirectFrom] attribute on "'.RedirectFromWithRoutePlaceholderInAnotherEnvController::class.'::action()" must not contain a "{route}" placeholder.',
        ];

        yield 'without keeping the query parameters required by its route' => [
            RedirectFromWithoutQueryParamsController::class,
            'The #[RedirectFrom] attribute on "'.RedirectFromWithoutQueryParamsController::class.'::export()" must set "keepQueryParams" to true, as its route requires query parameters ("format").',
        ];

        yield 'without keeping a query parameter that its path does not give' => [
            RedirectFromWithMissingQueryParamInPathController::class,
            'The #[RedirectFrom] attribute on "'.RedirectFromWithMissingQueryParamInPathController::class.'::export()" must set "keepQueryParams" to true, as its route requires query parameters ("year").',
        ];

        yield 'without keeping a query parameter named like a variable of its route' => [
            RedirectFromWithQueryParamNamedLikeAVariableController::class,
            'The #[RedirectFrom] attribute on "'.RedirectFromWithQueryParamNamedLikeAVariableController::class.'::export()" must set "keepQueryParams" to true, as its route requires query parameters ("format").',
        ];

        yield 'with a route placeholder in the host of its route' => [
            RedirectFromWithRoutePlaceholderInHostController::class,
            'The #[RedirectFrom] attribute on "'.RedirectFromWithRoutePlaceholderInHostController::class.'::action()" cannot redirect to a route whose host "{route}.shop.test" contains a "{route}" placeholder.',
        ];

        yield 'with a placeholder of the host of its route' => [
            RedirectFromWithHostPlaceholderInPathController::class,
            'The path "/t/{tenant}/dashboard" of the #[RedirectFrom] attribute on "'.RedirectFromWithHostPlaceholderInPathController::class.'::dashboard()" must not contain the "{tenant}" placeholder of the host "{tenant}.example.com" of its route.',
        ];

        yield 'with a constrained placeholder of the host of its route' => [
            RedirectFromWithConstrainedHostPlaceholderInPathController::class,
            'The path "/t/{tenant<[a-z]+>}/dashboard" of the #[RedirectFrom] attribute on "'.RedirectFromWithConstrainedHostPlaceholderInPathController::class.'::dashboard()" must not contain the "{tenant}" placeholder of the host "{tenant}.example.com" of its route.',
        ];

        yield 'with a name used by another route' => [
            RedirectFromWithUsedNameController::class,
            'The route name "show_redirect" of the #[RedirectFrom] attribute on "'.RedirectFromWithUsedNameController::class.'::show()" is already used. Set the "name" argument of the attribute to choose another one.',
        ];

        yield 'with a name used by a route declared before' => [
            RedirectFromWithPreviouslyUsedNameController::class,
            'The route name "show_redirect" of the #[RedirectFrom] attribute on "'.RedirectFromWithPreviouslyUsedNameController::class.'::show()" is already used. Set the "name" argument of the attribute to choose another one.',
        ];

        yield 'with a name used by another redirect' => [
            RedirectFromWithDuplicateNameController::class,
            'The route name "old" of the #[RedirectFrom] attribute on "'.RedirectFromWithDuplicateNameController::class.'::action()" is already used. Set the "name" argument of the attribute to choose another one.',
        ];

        yield 'with the name of a localized route' => [
            RedirectFromWithLocalizedRouteNameController::class,
            'The route name "about" of the #[RedirectFrom] attribute on "'.RedirectFromWithLocalizedRouteNameController::class.'::about()" is already used. Set the "name" argument of the attribute to choose another one.',
        ];

        yield 'with the name of an alias' => [
            RedirectFromWithAliasNameController::class,
            'The route name "homepage" of the #[RedirectFrom] attribute on "'.RedirectFromWithAliasNameController::class.'::about()" is already used. Set the "name" argument of the attribute to choose another one.',
        ];

        yield 'with the name of a later localized route' => [
            RedirectFromWithLaterLocalizedRouteNameController::class,
            'The route name "about" of the #[RedirectFrom] attribute on "'.RedirectFromWithLaterLocalizedRouteNameController::class.'::home()" is already used. Set the "name" argument of the attribute to choose another one.',
        ];
    }

    private function redirectFrom(string $class, string $uri, string|array|null $prefix = null, bool $localeListener = true): Response
    {
        $routes = $this->loader->load($class);
        if (null !== $prefix) {
            (new ImportConfigurator(new RouteCollection(), $routes))->prefix($prefix);
        }
        $request = Request::create($uri);
        $context = (new RequestContext())->fromRequest($request);
        $parameters = (new UrlMatcher($routes, $context))->matchRequest($request);
        $this->assertSame(RedirectController::class.'::redirectAction', $parameters['_controller'] ?? null, \sprintf('"%s" matches the "%s" route.', $uri, $parameters['_route']));
        $request->attributes->set('_route_params', array_diff_key($parameters, ['_route' => true, '_controller' => true]));
        if ($localeListener) {
            $context->setParameter('_locale', $parameters['_locale'] ?? 'en');
        }

        return (new RedirectController(new UrlGenerator($routes, $context)))->redirectAction($request, $parameters['route'], $parameters['permanent'] ?? false, $parameters['ignoreAttributes'] ?? false, $parameters['keepRequestMethod'] ?? false, $parameters['keepQueryParams'] ?? false);
    }
}
