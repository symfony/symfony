<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Generator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteCircularReferenceException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class UrlGeneratorTest extends TestCase
{
    public function testAbsoluteUrlWithPort80()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertEquals('http://localhost/app.php/testing', $url);
    }

    public function testAbsoluteSecureUrlWithPort443()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes, ['scheme' => 'https'])->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertEquals('https://localhost/app.php/testing', $url);
    }

    public function testAbsoluteUrlWithNonStandardPort()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes, ['httpPort' => 8080])->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertEquals('http://localhost:8080/app.php/testing', $url);
    }

    public function testAbsoluteSecureUrlWithNonStandardPort()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes, ['httpsPort' => 8080, 'scheme' => 'https'])->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertEquals('https://localhost:8080/app.php/testing', $url);
    }

    public function testRelativeUrlWithoutParameters()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertEquals('/app.php/testing', $url);
    }

    public function testRelativeUrlWithParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}'));
        $url = $this->getGenerator($routes)->generate('test', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertEquals('/app.php/testing/bar', $url);
    }

    public function testRelativeUrlWithNullParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing.{format}', ['format' => null]));
        $url = $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertEquals('/app.php/testing', $url);
    }

    public function testRelativeUrlWithNullParameterButNotOptional()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}/bar', ['foo' => null]));

        $this->expectException(InvalidParameterException::class);

        // This must raise an exception because the default requirement for "foo" is "[^/]+" which is not met with these params.
        // Generating path "/testing//bar" would be wrong as matching this route would fail.
        $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function testRelativeUrlWithOptionalZeroParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{page}'));
        $url = $this->getGenerator($routes)->generate('test', ['page' => 0], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertEquals('/app.php/testing/0', $url);
    }

    public function testNotPassedOptionalParameterInBetween()
    {
        $routes = $this->getRoutes('test', new Route('/{slug}/{page}', ['slug' => 'index', 'page' => 0]));
        $this->assertSame('/app.php/index/1', $this->getGenerator($routes)->generate('test', ['page' => 1]));
        $this->assertSame('/app.php/', $this->getGenerator($routes)->generate('test'));
    }

    #[DataProvider('valuesProvider')]
    public function testRelativeUrlWithExtraParameters(string $expectedQueryString, string $parameter, $value)
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes)->generate('test', [$parameter => $value], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertSame('/app.php/testing'.$expectedQueryString, $url);
    }

    #[DataProvider('valuesProvider')]
    public function testAbsoluteUrlWithExtraParameters(string $expectedQueryString, string $parameter, $value)
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes)->generate('test', [$parameter => $value], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertSame('http://localhost/app.php/testing'.$expectedQueryString, $url);
    }

    public static function valuesProvider(): array
    {
        $stdClass = new \stdClass();
        $stdClass->baz = 'bar';

        $nestedStdClass = new \stdClass();
        $nestedStdClass->nested = $stdClass;

        $sharedLeaf = new \stdClass();
        $sharedLeaf->baz = 'bar';
        $sharedObject = new \stdClass();
        $sharedObject->left = $sharedLeaf;
        $sharedObject->right = $sharedLeaf;

        return [
            'null' => ['', 'foo', null],
            'string' => ['?foo=bar', 'foo', 'bar'],
            'boolean-false' => ['?foo=0', 'foo', false],
            'boolean-true' => ['?foo=1', 'foo', true],
            'object implementing __toString()' => ['?foo=bar', 'foo', new StringableObject()],
            'object implementing __toString() but has public property' => ['?foo%5Bfoo%5D=property', 'foo', new StringableObjectWithPublicProperty()],
            'object implementing __toString() in nested array' => ['?foo%5Bbaz%5D=bar', 'foo', ['baz' => new StringableObject()]],
            'object implementing __toString() in nested array but has public property' => ['?foo%5Bbaz%5D%5Bfoo%5D=property', 'foo', ['baz' => new StringableObjectWithPublicProperty()]],
            'stdClass' => ['?foo%5Bbaz%5D=bar', 'foo', $stdClass],
            'stdClass in nested stdClass' => ['?foo%5Bnested%5D%5Bbaz%5D=bar', 'foo', $nestedStdClass],
            'non stringable object' => ['', 'foo', new NonStringableObject()],
            'non stringable object but has public property' => ['?foo%5Bfoo%5D=property', 'foo', new NonStringableObjectWithPublicProperty()],
            'numeric key' => ['?123=foo', '123', 'foo'],
            // a shared (acyclic) reference must not be mistaken for a circular one
            'object with a shared acyclic reference' => ['?foo%5Bleft%5D%5Bbaz%5D=bar&foo%5Bright%5D%5Bbaz%5D=bar', 'foo', $sharedObject],
        ];
    }

    public function testGenerateWithMixedQueryParameters()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $tag = new StringableObject();
        $filter = (object) ['tag' => $tag];

        $url = $this->getGenerator($routes)->generate('test', [
            'page' => 2,
            'sort' => $tag,
            'include' => [$filter],
            'active' => false,
            'exclude' => [$filter],
            '_fragment' => 'results',
        ]);

        $this->assertSame('/app.php/testing?page=2&sort=bar&include%5B0%5D%5Btag%5D=bar&active=0&exclude%5B0%5D%5Btag%5D=bar#results', $url);
        $this->assertSame($tag, $filter->tag);
    }

    public function testGenerateWithQueryParametersLeavesNoGarbageCycle()
    {
        $generator = $this->getGenerator($this->getRoutes('test', new Route('/testing')));
        gc_collect_cycles();

        $this->assertSame('/app.php/testing?sort=bar&filter%5B0%5D%5Btag%5D=bar', $generator->generate('test', ['sort' => new StringableObject(), 'filter' => [(object) ['tag' => new StringableObject()]]]));
        $this->assertSame(0, gc_collect_cycles());
    }

    public function testGenerateWithCircularObjectReferenceInQueryArray()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $filter = new \stdClass();
        $filter->children = [$filter];

        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Parameters for route "test" cannot contain a circular reference');

        $this->getGenerator($routes)->generate('test', ['_query' => ['filters' => [$filter]]]);
    }

    public function testGenerateWithCircularObjectReference()
    {
        $a = new \stdClass();
        $b = new \stdClass();
        $a->b = $b;
        $b->a = $a;

        $routes = $this->getRoutes('test', new Route('/testing'));

        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Parameters for route "test" cannot contain a circular reference');

        $this->getGenerator($routes)->generate('test', ['foo' => $a]);
    }

    public function testUrlWithExtraParametersFromGlobals()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $generator = $this->getGenerator($routes);
        $context = new RequestContext('/app.php');
        $context->setParameter('bar', 'bar');
        $generator->setContext($context);
        $url = $generator->generate('test', ['foo' => 'bar']);

        $this->assertEquals('/app.php/testing?foo=bar', $url);
    }

    public function testUrlWithGlobalParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}'));
        $generator = $this->getGenerator($routes);
        $context = new RequestContext('/app.php');
        $context->setParameter('foo', 'bar');
        $generator->setContext($context);
        $url = $generator->generate('test', []);

        $this->assertEquals('/app.php/testing/bar', $url);
    }

    public function testGlobalParameterHasHigherPriorityThanDefault()
    {
        $routes = $this->getRoutes('test', new Route('/{_locale}', ['_locale' => 'en']));
        $generator = $this->getGenerator($routes);
        $context = new RequestContext('/app.php');
        $context->setParameter('_locale', 'de');
        $generator->setContext($context);
        $url = $generator->generate('test', []);

        $this->assertSame('/app.php/de', $url);
    }

    public function testGenerateWithDefaultLocale()
    {
        $routes = new RouteCollection();

        $route = new Route('');

        $name = 'test';

        foreach (['hr' => '/foo', 'en' => '/bar'] as $locale => $path) {
            $localizedRoute = clone $route;
            $localizedRoute->setDefault('_locale', $locale);
            $localizedRoute->setRequirement('_locale', $locale);
            $localizedRoute->setDefault('_canonical_route', $name);
            $localizedRoute->setPath($path);
            $routes->add($name.'.'.$locale, $localizedRoute);
        }

        $generator = $this->getGenerator($routes, [], null, 'hr');

        $this->assertSame(
            'http://localhost/app.php/foo',
            $generator->generate($name, [], UrlGeneratorInterface::ABSOLUTE_URL)
        );
    }

    public function testGenerateWithOverriddenParameterLocale()
    {
        $routes = new RouteCollection();

        $route = new Route('');

        $name = 'test';

        foreach (['hr' => '/foo', 'en' => '/bar'] as $locale => $path) {
            $localizedRoute = clone $route;
            $localizedRoute->setDefault('_locale', $locale);
            $localizedRoute->setRequirement('_locale', $locale);
            $localizedRoute->setDefault('_canonical_route', $name);
            $localizedRoute->setPath($path);
            $routes->add($name.'.'.$locale, $localizedRoute);
        }

        $generator = $this->getGenerator($routes, [], null, 'hr');

        $this->assertSame(
            'http://localhost/app.php/bar',
            $generator->generate($name, ['_locale' => 'en'], UrlGeneratorInterface::ABSOLUTE_URL)
        );
    }

    public function testGenerateWithOverriddenParameterLocaleFromRequestContext()
    {
        $routes = new RouteCollection();

        $route = new Route('');

        $name = 'test';

        foreach (['hr' => '/foo', 'en' => '/bar'] as $locale => $path) {
            $localizedRoute = clone $route;
            $localizedRoute->setDefault('_locale', $locale);
            $localizedRoute->setRequirement('_locale', $locale);
            $localizedRoute->setDefault('_canonical_route', $name);
            $localizedRoute->setPath($path);
            $routes->add($name.'.'.$locale, $localizedRoute);
        }

        $generator = $this->getGenerator($routes, [], null, 'hr');

        $context = new RequestContext('/app.php');
        $context->setParameter('_locale', 'en');
        $generator->setContext($context);

        $this->assertSame(
            'http://localhost/app.php/bar',
            $generator->generate($name, [], UrlGeneratorInterface::ABSOLUTE_URL)
        );
    }

    public function testDumpWithLocalizedRoutesPreserveTheGoodLocaleInTheUrl()
    {
        $routeCollection = new RouteCollection();

        $routeCollection->add('foo.en', (new Route('/{_locale}/fork'))->setDefault('_locale', 'en')->setDefault('_canonical_route', 'foo')->setRequirement('_locale', 'en'));
        $routeCollection->add('foo.fr', (new Route('/{_locale}/fourchette'))->setDefault('_locale', 'fr')->setDefault('_canonical_route', 'foo')->setRequirement('_locale', 'fr'));
        $routeCollection->add('fun.en', (new Route('/fun'))->setDefault('_locale', 'en')->setDefault('_canonical_route', 'fun')->setRequirement('_locale', 'en'));
        $routeCollection->add('fun.fr', (new Route('/amusant'))->setDefault('_locale', 'fr')->setDefault('_canonical_route', 'fun')->setRequirement('_locale', 'fr'));

        $urlGenerator = $this->getGenerator($routeCollection);
        $urlGenerator->getContext()->setParameter('_locale', 'fr');

        $this->assertSame('/app.php/fr/fourchette', $urlGenerator->generate('foo'));
        $this->assertSame('/app.php/en/fork', $urlGenerator->generate('foo.en'));
        $this->assertSame('/app.php/en/fork', $urlGenerator->generate('foo', ['_locale' => 'en']));
        $this->assertSame('/app.php/fr/fourchette', $urlGenerator->generate('foo.fr', ['_locale' => 'en']));

        $this->assertSame('/app.php/amusant', $urlGenerator->generate('fun'));
        $this->assertSame('/app.php/fun', $urlGenerator->generate('fun.en'));
        $this->assertSame('/app.php/fun', $urlGenerator->generate('fun', ['_locale' => 'en']));
        $this->assertSame('/app.php/amusant', $urlGenerator->generate('fun.fr', ['_locale' => 'en']));
    }

    public function testGenerateIgnoresUnrelatedRouteWithLocaleSuffix()
    {
        $routes = $this->getRoutes('report', new Route('/report'));
        $routes->add('report.en', new Route('/special'));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setParameter('_locale', 'en');

        $this->assertSame('/app.php/report', $generator->generate('report'));
    }

    public function testGenerateIgnoresUnrelatedAliasWithLocaleSuffix()
    {
        $routes = $this->getRoutes('report', new Route('/report'));
        $routes->add('special', new Route('/special'));
        $routes->add('rapport', (new Route('/rapport'))->setDefault('_locale', 'fr'));
        $routes->addAlias('report.en', 'special');
        $routes->addAlias('report.de', 'rapport');

        $generator = $this->getGenerator($routes);

        $generator->getContext()->setParameter('_locale', 'en');
        $this->assertSame('/app.php/report', $generator->generate('report'));

        $generator->getContext()->setParameter('_locale', 'de');
        $this->assertSame('/app.php/report', $generator->generate('report'));
    }

    public function testLocalizedAliasRouteGeneratesCorrectUrlPerLocale()
    {
        $routeCollection = new RouteCollection();

        $routeCollection->add('foo.en', (new Route('/en/fork'))->setDefault('_locale', 'en')->setDefault('_canonical_route', 'foo')->setRequirement('_locale', 'en'));
        $routeCollection->add('foo.fr', (new Route('/fr/fourchette'))->setDefault('_locale', 'fr')->setDefault('_canonical_route', 'foo')->setRequirement('_locale', 'fr'));
        $routeCollection->addAlias('bar.en', 'foo.en');
        $routeCollection->addAlias('bar.fr', 'foo.fr');

        $urlGenerator = $this->getGenerator($routeCollection);
        $urlGenerator->getContext()->setParameter('_locale', 'fr');

        $this->assertSame('/app.php/fr/fourchette', $urlGenerator->generate('bar'));
        $this->assertSame('/app.php/en/fork', $urlGenerator->generate('bar', ['_locale' => 'en']));
        $this->assertSame('/app.php/fr/fourchette', $urlGenerator->generate('bar', ['_locale' => 'fr']));
    }

    #[DataProvider('provideLocalesOfLocalizedRoutes')]
    public function testGenerateWithLocalizedRoutesUsesTheLocaleOfTheSelectedRoute(?bool $strictRequirements, string $name, string $locale, string $expectedUrl)
    {
        $routes = new RouteCollection();
        foreach (['en' => '/{_locale}/about', 'fr' => '/{_locale}/a-propos'] as $routeLocale => $path) {
            $routes->add('about.'.$routeLocale, new Route($path, ['_locale' => $routeLocale, '_canonical_route' => 'about'], ['_locale' => $routeLocale], [], '{_locale}.example.com'));
        }
        $routes->add('plain', new Route('/{_locale}/plain', ['_locale' => 'en'], [], [], '{_locale}.example.com'));

        $generator = $this->getGenerator($routes, [], null, 'en');
        $generator->setStrictRequirements($strictRequirements);

        $this->assertSame($expectedUrl, $generator->generate($name, ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public static function provideLocalesOfLocalizedRoutes(): iterable
    {
        foreach (['strict' => true, 'lax' => false, 'unchecked' => null] as $mode => $strictRequirements) {
            yield 'locale of a route, '.$mode => [$strictRequirements, 'about', 'fr', 'http://fr.example.com/app.php/fr/a-propos'];
            yield 'locale with a region, '.$mode => [$strictRequirements, 'about', 'fr_FR', 'http://fr.example.com/app.php/fr/a-propos'];
            yield 'locale left to the default one, '.$mode => [$strictRequirements, 'about', '0', 'http://en.example.com/app.php/en/about'];
            yield 'name of a localized route, '.$mode => [$strictRequirements, 'about.fr', 'en', 'http://fr.example.com/app.php/fr/a-propos'];
            yield 'route that is not localized, '.$mode => [$strictRequirements, 'plain', 'fr_FR', 'http://fr_FR.example.com/app.php/fr_FR/plain'];
        }
    }

    public function testGenerateWithLocalizedAliasUsesTheLocaleOfItsRoute()
    {
        $routes = new RouteCollection();
        $routes->add('rapport', new Route('/{_locale}/rapport', ['_locale' => 'de'], [], [], '{_locale}.example.com'));
        $routes->add('bericht', new Route('/bericht', ['_locale' => 'de']));
        $routes->addAlias('report.de', 'rapport');
        $routes->addAlias('summary.de', 'bericht');

        $generator = $this->getGenerator($routes, [], null, 'en');

        $this->assertSame('http://de.example.com/app.php/de/rapport', $generator->generate('report', ['_locale' => 'de'], UrlGeneratorInterface::ABSOLUTE_URL));
        $this->assertSame('http://de.example.com/app.php/de/rapport', $generator->generate('report', ['_locale' => 'de_AT'], UrlGeneratorInterface::ABSOLUTE_URL));
        $this->assertSame('http://de.example.com/app.php/de/rapport', $generator->generate('report.de', ['_locale' => 'en'], UrlGeneratorInterface::ABSOLUTE_URL));
        $this->assertSame('/app.php/bericht', $generator->generate('summary', ['_locale' => 'de_AT']));
    }

    public function testGenerateWithoutRoutes()
    {
        $routes = $this->getRoutes('foo', new Route('/testing/{foo}'));

        $this->expectException(RouteNotFoundException::class);

        $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testGenerateWithInvalidLocale()
    {
        $routes = new RouteCollection();
        $route = new Route('');
        $name = 'test';

        foreach (['hr' => '/foo', 'en' => '/bar'] as $locale => $path) {
            $localizedRoute = clone $route;
            $localizedRoute->setDefault('_locale', $locale);
            $localizedRoute->setRequirement('_locale', $locale);
            $localizedRoute->setDefault('_canonical_route', $name);
            $localizedRoute->setPath($path);
            $routes->add($name.'.'.$locale, $localizedRoute);
        }

        $generator = $this->getGenerator($routes, [], null, 'fr');

        $this->expectException(RouteNotFoundException::class);

        $generator->generate($name);
    }

    public function testGenerateForRouteWithoutMandatoryParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}'));

        $this->expectException(MissingMandatoryParametersException::class);
        $this->expectExceptionMessage('Some mandatory parameters are missing ("foo") to generate a URL for route "test".');

        $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testGenerateForRouteWithInvalidOptionalParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', ['foo' => '1'], ['foo' => 'd+']));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testGenerateForRouteWithInvalidParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', [], ['foo' => '1|2']));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => '0'], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testGenerateForRouteWithAlternationRequirementRejectsSubstringMatch()
    {
        $routes = $this->getRoutes('test', new Route('/{_locale}/blog', [], ['_locale' => 'en|fr|vi|de']));

        $this->expectException(InvalidParameterException::class);
        $this->getGenerator($routes)->generate('test', ['_locale' => '/evil.com']);
    }

    public function testGenerateForRouteWithInvalidOptionalParameterNonStrict()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', ['foo' => '1'], ['foo' => 'd+']));
        $generator = $this->getGenerator($routes);
        $generator->setStrictRequirements(false);
        $this->assertSame('', $generator->generate('test', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testGenerateForRouteWithInvalidOptionalParameterNonStrictWithLogger()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', ['foo' => '1'], ['foo' => 'd+']));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error');
        $generator = $this->getGenerator($routes, [], $logger);
        $generator->setStrictRequirements(false);
        $this->assertSame('', $generator->generate('test', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testGenerateForRouteWithInvalidParameterButDisabledRequirementsCheck()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', ['foo' => '1'], ['foo' => 'd+']));
        $generator = $this->getGenerator($routes);
        $generator->setStrictRequirements(null);
        $this->assertSame('/app.php/testing/bar', $generator->generate('test', ['foo' => 'bar']));
    }

    public function testGenerateForRouteWithInvalidMandatoryParameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', [], ['foo' => 'd+']));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testGenerateForRouteWithParameterNotMatchingTheCaseOfTheRequirement()
    {
        $routes = $this->getRoutes('test', new Route('/{_locale}/testing', [], ['_locale' => 'en|fr']));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['_locale' => 'EN']);
    }

    public function testGenerateForRouteWithParameterEndingWithANewline()
    {
        $routes = $this->getRoutes('test', new Route('/{_locale}/testing', [], ['_locale' => 'en|fr']));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['_locale' => "en\n"]);
    }

    public function testGenerateForRouteWithParameterContainingANewline()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', [], ['foo' => '.+']));

        $this->assertSame('/app.php/testing/a%0Ab', $this->getGenerator($routes)->generate('test', ['foo' => "a\nb"]));
    }

    public function testGenerateForRouteWithInvalidUtf8Parameter()
    {
        $routes = $this->getRoutes('test', new Route('/testing/{foo}', [], ['foo' => '\pL+'], ['utf8' => true]));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => 'abc123'], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testRequiredParamAndEmptyPassed()
    {
        $routes = $this->getRoutes('test', new Route('/{slug}', [], ['slug' => '.+']));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['slug' => '']);
    }

    public function testSchemeRequirementDoesNothingIfSameCurrentScheme()
    {
        $routes = $this->getRoutes('test', new Route('/', [], [], [], '', ['http']));
        $this->assertEquals('/app.php/', $this->getGenerator($routes)->generate('test'));

        $routes = $this->getRoutes('test', new Route('/', [], [], [], '', ['https']));
        $this->assertEquals('/app.php/', $this->getGenerator($routes, ['scheme' => 'https'])->generate('test'));
    }

    public function testSchemeRequirementForcesAbsoluteUrl()
    {
        $routes = $this->getRoutes('test', new Route('/', [], [], [], '', ['https']));
        $this->assertEquals('https://localhost/app.php/', $this->getGenerator($routes)->generate('test'));

        $routes = $this->getRoutes('test', new Route('/', [], [], [], '', ['http']));
        $this->assertEquals('http://localhost/app.php/', $this->getGenerator($routes, ['scheme' => 'https'])->generate('test'));
    }

    public function testSchemeRequirementCreatesUrlForFirstRequiredScheme()
    {
        $routes = $this->getRoutes('test', new Route('/', [], [], [], '', ['Ftp', 'https']));
        $this->assertEquals('ftp://localhost/app.php/', $this->getGenerator($routes)->generate('test'));
    }

    public function testPathWithTwoStartingSlashes()
    {
        $routes = $this->getRoutes('test', new Route('//path-and-not-domain'));

        // this must not generate '//path-and-not-domain' because that would be a network path
        $this->assertSame('/path-and-not-domain', $this->getGenerator($routes, ['BaseUrl' => ''])->generate('test'));
    }

    #[DataProvider('provideParametersThatStartThePathWithTwoSlashes')]
    public function testParametersThatStartThePathWithTwoSlashes(?bool $strictRequirements, string $routePath, array $requirements, array $parameters, string $path)
    {
        $routes = $this->getRoutes('test', new Route($routePath, [], $requirements));
        $generator = $this->getGenerator($routes, ['BaseUrl' => '']);
        $generator->setStrictRequirements($strictRequirements);

        $this->assertSame('/%2F'.substr($path, 2), $generator->generate('test', $parameters));
        $this->assertSame('http://localhost'.$path, $generator->generate('test', $parameters, UrlGeneratorInterface::ABSOLUTE_URL));

        $generator->getContext()->setHost('');
        $this->assertSame('/%2F'.substr($path, 2), $generator->generate('test', $parameters, UrlGeneratorInterface::ABSOLUTE_URL));

        $generator->getContext()->setBaseUrl('/app.php');
        $this->assertSame('/app.php'.$path, $generator->generate('test', $parameters));
    }

    public static function provideParametersThatStartThePathWithTwoSlashes()
    {
        yield [null, '/{_locale}/blog/rss.xml', ['_locale' => 'en|fr|vi|zh_CN'], ['_locale' => '/evil.com'], '//evil.com/blog/rss.xml'];

        foreach ([true, false, null] as $strictRequirements) {
            yield [$strictRequirements, '/{slug}', ['slug' => '.+'], ['slug' => '/evil.example'], '//evil.example'];
            yield [$strictRequirements, '/{slug}', ['slug' => '.+'], ['slug' => '//evil.example'], '///evil.example'];
            yield [$strictRequirements, '/{dir}/{slug}', ['dir' => '.*'], ['dir' => '', 'slug' => 'evil.example'], '//evil.example'];
        }
    }

    public function testNoTrailingSlashForMultipleOptionalParameters()
    {
        $routes = $this->getRoutes('test', new Route('/category/{slug1}/{slug2}/{slug3}', ['slug2' => null, 'slug3' => null]));

        $this->assertEquals('/app.php/category/foo', $this->getGenerator($routes)->generate('test', ['slug1' => 'foo']));
    }

    public function testWithAnIntegerAsADefaultValue()
    {
        $routes = $this->getRoutes('test', new Route('/{default}', ['default' => 0]));

        $this->assertEquals('/app.php/foo', $this->getGenerator($routes)->generate('test', ['default' => 'foo']));
    }

    public function testNullForOptionalParameterIsIgnored()
    {
        $routes = $this->getRoutes('test', new Route('/test/{default}', ['default' => 0]));

        $this->assertEquals('/app.php/test', $this->getGenerator($routes)->generate('test', ['default' => null]));
    }

    public function testQueryParamSameAsDefault()
    {
        $routes = $this->getRoutes('test', new Route('/test', ['page' => 1]));

        $this->assertSame('/app.php/test?page=2', $this->getGenerator($routes)->generate('test', ['page' => 2]));
        $this->assertSame('/app.php/test', $this->getGenerator($routes)->generate('test', ['page' => 1]));
        $this->assertSame('/app.php/test', $this->getGenerator($routes)->generate('test', ['page' => '1']));
        $this->assertSame('/app.php/test', $this->getGenerator($routes)->generate('test'));
    }

    public function testArrayQueryParamSameAsDefault()
    {
        $routes = $this->getRoutes('test', new Route('/test', ['array' => ['foo', 'bar']]));

        $this->assertSame('/app.php/test?array%5B0%5D=bar&array%5B1%5D=foo', $this->getGenerator($routes)->generate('test', ['array' => ['bar', 'foo']]));
        $this->assertSame('/app.php/test?array%5Ba%5D=foo&array%5Bb%5D=bar', $this->getGenerator($routes)->generate('test', ['array' => ['a' => 'foo', 'b' => 'bar']]));
        $this->assertSame('/app.php/test', $this->getGenerator($routes)->generate('test', ['array' => ['foo', 'bar']]));
        $this->assertSame('/app.php/test', $this->getGenerator($routes)->generate('test', ['array' => [1 => 'bar', 0 => 'foo']]));
        $this->assertSame('/app.php/test', $this->getGenerator($routes)->generate('test'));
    }

    public function testGenerateWithSpecialRouteName()
    {
        $routes = $this->getRoutes('$péß^a|', new Route('/bar'));

        $this->assertSame('/app.php/bar', $this->getGenerator($routes)->generate('$péß^a|'));
    }

    public function testUrlEncoding()
    {
        $expectedPath = '/app.php/@:%5B%5D/%28%29*%27%22%20+,;-._~%26%24%3C%3E|%7B%7D%25%5C%5E%60!%3Ffoo=bar%23id'
            .'/@:%5B%5D/%28%29*%27%22%20+,;-._~%26%24%3C%3E|%7B%7D%25%5C%5E%60!%3Ffoo=bar%23id'
            .'?query=@:%5B%5D/%28%29*%27%22%20%2B,;-._~%26%24%3C%3E%7C%7B%7D%25%5C%5E%60!?foo%3Dbar%23id';

        // This tests the encoding of reserved characters that are used for delimiting of URI components (defined in RFC 3986)
        // and other special ASCII chars. These chars are tested as static text path, variable path and query param.
        $chars = '@:[]/()*\'" +,;-._~&$<>|{}%\\^`!?foo=bar#id';
        $routes = $this->getRoutes('test', new Route("/$chars/{varpath}", [], ['varpath' => '.+']));
        $this->assertSame($expectedPath, $this->getGenerator($routes)->generate('test', [
            'varpath' => $chars,
            'query' => $chars,
        ]));
    }

    public function testEncodingOfRelativePathSegments()
    {
        $routes = $this->getRoutes('test', new Route('/dir/../dir/..'));
        $this->assertSame('/app.php/dir/%2E%2E/dir/%2E%2E', $this->getGenerator($routes)->generate('test'));
        $routes = $this->getRoutes('test', new Route('/dir/./dir/.'));
        $this->assertSame('/app.php/dir/%2E/dir/%2E', $this->getGenerator($routes)->generate('test'));
        $routes = $this->getRoutes('test', new Route('/a./.a/a../..a/...'));
        $this->assertSame('/app.php/a./.a/a../..a/...', $this->getGenerator($routes)->generate('test'));
    }

    #[DataProvider('provideParametersThatMakeDotSegments')]
    public function testParametersThatMakeDotSegments(string $routePath, array $requirements, array $parameters)
    {
        $routes = $this->getRoutes('test', new Route($routePath, [], $requirements));

        $this->expectException(InvalidParameterException::class);
        $this->getGenerator($routes)->generate('test', $parameters);
    }

    public static function provideParametersThatMakeDotSegments()
    {
        yield ['/foo/{path}/bar', ['path' => '.+'], ['path' => '../../..']];
        yield ['/foo/{path}/bar', ['path' => '.+'], ['path' => '././.']];
        yield ['/foo/{path}/bar', ['path' => '.+'], ['path' => '../././..']];
        yield ['/foo/{path}', ['path' => '.+'], ['path' => '../../..']];
        yield ['/foo/{path}', ['path' => '.+'], ['path' => '././.']];
        yield ['/foo/{path}', ['path' => '.+'], ['path' => '../admin']];
        yield ['/foo/{path}', ['path' => '.+'], ['path' => 'a/..']];
        yield ['/{path}', ['path' => '.+'], ['path' => '/./evil.example']];
        yield ['/user/{id}/edit', [], ['id' => '..']];
        yield ['/user/{id}/edit', [], ['id' => '.']];
        yield ['/foo/.{suffix}', [], ['suffix' => '.']];
        yield ['/foo/.{suffix}', ['suffix' => '.+'], ['suffix' => '/bar']];
        yield ['/foo/{path}./bar', ['path' => '.+'], ['path' => 'a/']];
        yield ['/foo/{path}', ['path' => '.+'], ['path' => 'a%2F..%2F..%2Fadmin']];
        yield ['/foo/{path}', ['path' => '.+'], ['path' => '..%2Fadmin']];
        yield ['/foo/{path}/bar', ['path' => '.+'], ['path' => 'a/b%2F.']];
        yield ['/foo/{a}{b}', ['a' => '.+', 'b' => '.+'], ['a' => 'x/..', 'b' => '%2Fy']];
    }

    #[DataProvider('provideNonStrictRequirements')]
    public function testParametersThatMakeDotSegmentsInNonStrictMode(?bool $strictRequirements)
    {
        $routes = $this->getRoutes('test', new Route('/foo/{path}', [], ['path' => '.+']));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error');
        $generator = $this->getGenerator($routes, [], $logger);
        $generator->setStrictRequirements($strictRequirements);

        $this->assertSame('', $generator->generate('test', ['path' => '../admin']));
    }

    public static function provideNonStrictRequirements()
    {
        yield [false];
        yield [null];
    }

    public function testParametersWithDotsThatDoNotMakeDotSegments()
    {
        $routes = $this->getRoutes('test', new Route('/foo/{path}.json', [], ['path' => '.+']));
        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/foo/.../a../..a/.a/a..json', $generator->generate('test', ['path' => '.../a../..a/.a/a.']));
        $this->assertSame('/app.php/foo/a/..json', $generator->generate('test', ['path' => 'a/.']));
    }

    public function testEncodingOfSlashInPath()
    {
        $routes = $this->getRoutes('test', new Route('/dir/{path}/dir2', [], ['path' => '.+']));
        $this->assertSame('/app.php/dir/foo/bar%2Fbaz/dir2', $this->getGenerator($routes)->generate('test', ['path' => 'foo/bar%2Fbaz']));
    }

    public function testEncodingWithCustomDecodedChars()
    {
        $routes = $this->getRoutes('test', new Route('/dir/{path}'));
        $generator = new class($routes, new RequestContext('/app.php')) extends UrlGenerator {
            protected array $decodedChars = ['%40' => '@'];
        };

        $this->assertSame('/app.php%2Fdir%2Ffoo', $generator->generate('test', ['path' => 'foo']));
        $this->assertSame('/app.php%2Fdir%2Ffoo@bar', $generator->generate('test', ['path' => 'foo@bar']));
    }

    public function testEncodingOfSlashInQueryParameters()
    {
        $routes = $this->getRoutes('test', new Route('/get'));
        $this->assertSame('/app.php/get?query=foo/bar', $this->getGenerator($routes)->generate('test', ['query' => 'foo/bar']));
        $this->assertSame('/app.php/get?query=foo%2Fbar', $this->getGenerator($routes)->generate('test', ['query' => 'foo%2Fbar']));
    }

    public function testRequirementIsCheckedAgainstTheDecodedSlash()
    {
        $routes = $this->getRoutes('test', new Route('/dir/{path}/dir2', [], ['path' => '[a-z/]+']));
        $this->assertSame('/app.php/dir/foo/bar%2Fbaz/dir2', $this->getGenerator($routes)->generate('test', ['path' => 'foo/bar%2Fbaz']));
    }

    public function testDefaultRequirementOfVariableDisallowsEncodedSlash()
    {
        $this->expectException(InvalidParameterException::class);
        $routes = $this->getRoutes('test', new Route('/{page}.{_format}'));
        $this->getGenerator($routes)->generate('test', ['page' => 'index', '_format' => 'sl%2Fash']);
    }

    public function testEncodedSlashInNonStrictMode()
    {
        $routes = $this->getRoutes('test', new Route('/{page}.{_format}'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error');
        $generator = $this->getGenerator($routes, [], $logger);
        $generator->setStrictRequirements(false);

        $this->assertSame('', $generator->generate('test', ['page' => 'index', '_format' => 'sl%2Fash']));
    }

    public function testAdjacentVariables()
    {
        $routes = $this->getRoutes('test', new Route('/{x}{y}{z}.{_format}', ['z' => 'default-z', '_format' => 'html'], ['y' => '\d+']));
        $generator = $this->getGenerator($routes);
        $this->assertSame('/app.php/foo123', $generator->generate('test', ['x' => 'foo', 'y' => '123']));
        $this->assertSame('/app.php/foo123bar.xml', $generator->generate('test', ['x' => 'foo', 'y' => '123', 'z' => 'bar', '_format' => 'xml']));

        // The default requirement for 'x' should not allow the separator '.' in this case because it would otherwise match everything
        // and following optional variables like _format could never match.
        $this->expectException(InvalidParameterException::class);
        $generator->generate('test', ['x' => 'do.t', 'y' => '123', 'z' => 'bar', '_format' => 'xml']);
    }

    public function testOptionalVariableWithNoRealSeparator()
    {
        $routes = $this->getRoutes('test', new Route('/get{what}', ['what' => 'All']));
        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/get', $generator->generate('test'));
        $this->assertSame('/app.php/getSites', $generator->generate('test', ['what' => 'Sites']));
    }

    public function testRequiredVariableWithNoRealSeparator()
    {
        $routes = $this->getRoutes('test', new Route('/get{what}Suffix'));
        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/getSitesSuffix', $generator->generate('test', ['what' => 'Sites']));
    }

    public function testDefaultRequirementOfVariable()
    {
        $routes = $this->getRoutes('test', new Route('/{page}.{_format}'));
        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/index.mobile.html', $generator->generate('test', ['page' => 'index', '_format' => 'mobile.html']));
    }

    public function testImportantVariable()
    {
        $routes = $this->getRoutes('test', (new Route('/{page}.{!_format}'))->addDefaults(['_format' => 'mobile.html']));
        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/index.xml', $generator->generate('test', ['page' => 'index', '_format' => 'xml']));
        $this->assertSame('/app.php/index.mobile.html', $generator->generate('test', ['page' => 'index', '_format' => 'mobile.html']));
        $this->assertSame('/app.php/index.mobile.html', $generator->generate('test', ['page' => 'index']));
    }

    public function testImportantVariableWithNoDefault()
    {
        $routes = $this->getRoutes('test', new Route('/{page}.{!_format}'));
        $generator = $this->getGenerator($routes);

        $this->expectException(MissingMandatoryParametersException::class);
        $this->expectExceptionMessage('Some mandatory parameters are missing ("_format") to generate a URL for route "test".');

        $generator->generate('test', ['page' => 'index']);
    }

    public function testDefaultRequirementOfVariableDisallowsSlash()
    {
        $routes = $this->getRoutes('test', new Route('/{page}.{_format}'));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['page' => 'index', '_format' => 'sl/ash']);
    }

    public function testDefaultRequirementOfVariableDisallowsNextSeparator()
    {
        $routes = $this->getRoutes('test', new Route('/{page}.{_format}'));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['page' => 'do.t', '_format' => 'html']);
    }

    public function testWithHostDifferentFromContext()
    {
        $routes = $this->getRoutes('test', new Route('/{name}', [], [], [], '{locale}.example.com'));

        $this->assertEquals('//fr.example.com/app.php/Fabien', $this->getGenerator($routes)->generate('test', ['name' => 'Fabien', 'locale' => 'fr']));
    }

    public function testWithHostSameAsContext()
    {
        $routes = $this->getRoutes('test', new Route('/{name}', [], [], [], '{locale}.example.com'));

        $this->assertEquals('/app.php/Fabien', $this->getGenerator($routes, ['host' => 'fr.example.com'])->generate('test', ['name' => 'Fabien', 'locale' => 'fr']));
    }

    public function testWithHostSameAsContextAndAbsolute()
    {
        $routes = $this->getRoutes('test', new Route('/{name}', [], [], [], '{locale}.example.com'));

        $this->assertEquals('http://fr.example.com/app.php/Fabien', $this->getGenerator($routes, ['host' => 'fr.example.com'])->generate('test', ['name' => 'Fabien', 'locale' => 'fr'], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testUrlWithInvalidParameterInHost()
    {
        $routes = $this->getRoutes('test', new Route('/', [], ['foo' => 'bar'], [], '{foo}.example.com'));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => 'baz'], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function testUrlWithInvalidParameterInHostWhenParamHasADefaultValue()
    {
        $routes = $this->getRoutes('test', new Route('/', ['foo' => 'bar'], ['foo' => 'bar'], [], '{foo}.example.com'));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => 'baz'], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function testUrlWithInvalidParameterEqualsDefaultValueInHost()
    {
        $routes = $this->getRoutes('test', new Route('/', ['foo' => 'baz'], ['foo' => 'bar'], [], '{foo}.example.com'));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('test', ['foo' => 'baz'], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function testUrlWithInvalidParameterInHostInNonStrictMode()
    {
        $routes = $this->getRoutes('test', new Route('/', [], ['foo' => 'bar'], [], '{foo}.example.com'));
        $generator = $this->getGenerator($routes);
        $generator->setStrictRequirements(false);
        $this->assertSame('', $generator->generate('test', ['foo' => 'baz'], UrlGeneratorInterface::ABSOLUTE_PATH));
    }

    #[DataProvider('provideHostParametersWithForbiddenCharacters')]
    public function testHostParameterWithForbiddenCharacters(string $value)
    {
        $routes = $this->getRoutes('test', new Route('/dashboard', [], [], [], '{tenant}.example.com'));

        $this->expectException(InvalidParameterException::class);
        $this->getGenerator($routes)->generate('test', ['tenant' => $value], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public static function provideHostParametersWithForbiddenCharacters()
    {
        yield ['evil%2Ecom#'];
        yield ['3232235777/'];
        yield ['evil?'];
        yield ['user@evil'];
        yield ['evil\\'];
        yield ['evil:8080'];
        yield ['evil example'];
        yield ["evil\t"];
        yield ["evil\n"];
        yield ["evil\0"];
        yield ["evil\x7F"];
        yield ['evil<'];
        yield ['evil>'];
        yield ['evil^'];
        yield ['evil|'];
        yield ["evil\u{FF0E}com"];
        yield ["evil\u{3002}com"];
        yield ["evil\u{FF61}com"];
    }

    public function testHostParameterWithForbiddenCharactersAndPermissiveRequirement()
    {
        $routes = $this->getRoutes('test', new Route('/dashboard', [], ['tenant' => '.+'], [], '{tenant}.example.com'));

        $this->expectException(InvalidParameterException::class);
        $this->getGenerator($routes)->generate('test', ['tenant' => 'evil.example/'], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function testHostParameterWithIpv6Literal()
    {
        $routes = $this->getRoutes('test', new Route('/dashboard', [], ['domain' => '.+'], [], '{domain}'));
        $generator = $this->getGenerator($routes);

        $this->assertSame('http://[::1]/app.php/dashboard', $generator->generate('test', ['domain' => '[::1]'], UrlGeneratorInterface::ABSOLUTE_URL));

        $generator->setStrictRequirements(null);
        $this->assertSame('http://[::1]/app.php/dashboard', $generator->generate('test', ['domain' => '[::1]'], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    #[DataProvider('provideHostParametersThatAreNotIpv6Literals')]
    public function testHostParameterThatIsNotAnIpv6Literal(string $value)
    {
        $routes = $this->getRoutes('test', new Route('/dashboard', [], ['domain' => '.+'], [], '{domain}'));

        $this->expectException(InvalidParameterException::class);
        $this->getGenerator($routes)->generate('test', ['domain' => $value], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public static function provideHostParametersThatAreNotIpv6Literals()
    {
        yield ['[::1]:80'];
        yield ['[evil.com]'];
        yield ['[::1]x'];
    }

    #[DataProvider('provideNonStrictRequirements')]
    public function testHostParameterWithForbiddenCharactersInNonStrictMode(?bool $strictRequirements)
    {
        $routes = $this->getRoutes('test', new Route('/dashboard', [], [], [], '{tenant}.example.com'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error');
        $generator = $this->getGenerator($routes, [], $logger);
        $generator->setStrictRequirements($strictRequirements);

        $this->assertSame('', $generator->generate('test', ['tenant' => 'evil%2Ecom#'], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    #[DataProvider('provideRoutesWithAPlaceholder')]
    public function testParameterThatIsNotAString(Route $route)
    {
        $routes = $this->getRoutes('test', $route);

        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Parameter "foo" for route "test" must be a string ("array" given) to generate a corresponding URL.');
        $this->getGenerator($routes)->generate('test', ['foo' => ['evil.example']], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public static function provideRoutesWithAPlaceholder()
    {
        yield 'host' => [new Route('/about', [], [], [], '{foo}')];
        yield 'path' => [new Route('/about/{foo}')];
    }

    #[DataProvider('provideNonStrictRequirements')]
    public function testParameterThatIsNotAStringInNonStrictMode(?bool $strictRequirements)
    {
        $routes = $this->getRoutes('test', new Route('/about', [], [], [], '{foo}'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error');
        $generator = $this->getGenerator($routes, [], $logger);
        $generator->setStrictRequirements($strictRequirements);

        $this->assertSame('', $generator->generate('test', ['foo' => ['evil.example']], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testStringableParameters()
    {
        $routes = $this->getRoutes('test', new Route('/about/{foo}', [], [], [], '{bar}.example.com'));

        $this->assertSame('http://bar.example.com/app.php/about/bar', $this->getGenerator($routes)->generate('test', ['foo' => new StringableObject(), 'bar' => new StringableObjectWithPublicProperty()], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testHostParameterWithValidCharacters()
    {
        $routes = $this->getRoutes('test', new Route('/dashboard', [], ['tenant' => '.+'], [], '{tenant}.example.com'));
        $generator = $this->getGenerator($routes);

        $this->assertSame('http://a-b_c.d.example.com/app.php/dashboard', $generator->generate('test', ['tenant' => 'a-b_c.d'], UrlGeneratorInterface::ABSOLUTE_URL));
        $this->assertSame('http://bücher.example.com/app.php/dashboard', $generator->generate('test', ['tenant' => 'bücher'], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testHostIsCaseInsensitive()
    {
        $routes = $this->getRoutes('test', new Route('/', [], ['locale' => 'en|de|fr'], [], '{locale}.FooBar.com'));
        $generator = $this->getGenerator($routes);
        $this->assertSame('//EN.FooBar.com/app.php/', $generator->generate('test', ['locale' => 'EN'], UrlGeneratorInterface::NETWORK_PATH));
    }

    public function testDefaultHostIsUsedWhenContextHostIsEmpty()
    {
        $routes = $this->getRoutes('test', new Route('/path', ['domain' => 'my.fallback.host'], ['domain' => '.+'], [], '{domain}'));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setHost('');

        $this->assertSame('http://my.fallback.host/app.php/path', $generator->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testDefaultHostIsUsedWhenContextHostIsEmptyAndPathReferenceType()
    {
        $routes = $this->getRoutes('test', new Route('/path', ['domain' => 'my.fallback.host'], ['domain' => '.+'], [], '{domain}'));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setHost('');

        $this->assertSame('//my.fallback.host/app.php/path', $generator->generate('test', [], UrlGeneratorInterface::ABSOLUTE_PATH));
    }

    public function testAbsoluteUrlFallbackToPathIfHostIsEmptyAndSchemeIsHttp()
    {
        $routes = $this->getRoutes('test', new Route('/route'));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setHost('');
        $generator->getContext()->setScheme('https');

        $this->assertSame('/app.php/route', $generator->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testAbsoluteUrlFallbackToNetworkIfSchemeIsEmptyAndHostIsNot()
    {
        $routes = $this->getRoutes('test', new Route('/path'));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setHost('example.com');
        $generator->getContext()->setScheme('');

        $this->assertSame('//example.com/app.php/path', $generator->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testAbsoluteUrlFallbackToPathIfSchemeAndHostAreEmpty()
    {
        $routes = $this->getRoutes('test', new Route('/path'));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setHost('');
        $generator->getContext()->setScheme('');

        $this->assertSame('/app.php/path', $generator->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testAbsoluteUrlWithNonHttpSchemeAndEmptyHost()
    {
        $routes = $this->getRoutes('test', new Route('/path', [], [], [], '', ['file']));

        $generator = $this->getGenerator($routes);
        $generator->getContext()->setBaseUrl('');
        $generator->getContext()->setHost('');

        $this->assertSame('file:///path', $generator->generate('test', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    public function testGenerateNetworkPath()
    {
        $routes = $this->getRoutes('test', new Route('/{name}', [], [], [], '{locale}.example.com', ['http']));

        $this->assertSame('//fr.example.com/app.php/Fabien', $this->getGenerator($routes)->generate('test',
            ['name' => 'Fabien', 'locale' => 'fr'], UrlGeneratorInterface::NETWORK_PATH), 'network path with different host'
        );
        $this->assertSame('//fr.example.com/app.php/Fabien?query=string', $this->getGenerator($routes, ['host' => 'fr.example.com'])->generate('test',
            ['name' => 'Fabien', 'locale' => 'fr', 'query' => 'string'], UrlGeneratorInterface::NETWORK_PATH), 'network path although host same as context'
        );
        $this->assertSame('http://fr.example.com/app.php/Fabien', $this->getGenerator($routes, ['scheme' => 'https'])->generate('test',
            ['name' => 'Fabien', 'locale' => 'fr'], UrlGeneratorInterface::NETWORK_PATH), 'absolute URL because scheme requirement does not match context'
        );
        $this->assertSame('http://fr.example.com/app.php/Fabien', $this->getGenerator($routes)->generate('test',
            ['name' => 'Fabien', 'locale' => 'fr'], UrlGeneratorInterface::ABSOLUTE_URL), 'absolute URL with same scheme because it is requested'
        );
    }

    public function testGenerateRelativePath()
    {
        $routes = new RouteCollection();
        $routes->add('article', new Route('/{author}/{article}/'));
        $routes->add('comments', new Route('/{author}/{article}/comments'));
        $routes->add('host', new Route('/{article}', [], [], [], '{author}.example.com'));
        $routes->add('scheme', new Route('/{author}/blog', [], [], [], '', ['https']));
        $routes->add('unrelated', new Route('/about'));

        $generator = $this->getGenerator($routes, ['host' => 'example.com', 'pathInfo' => '/fabien/symfony-is-great/']);

        $this->assertSame('comments', $generator->generate('comments',
            ['author' => 'fabien', 'article' => 'symfony-is-great'], UrlGeneratorInterface::RELATIVE_PATH)
        );
        $this->assertSame('comments?page=2', $generator->generate('comments',
            ['author' => 'fabien', 'article' => 'symfony-is-great', 'page' => 2], UrlGeneratorInterface::RELATIVE_PATH)
        );
        $this->assertSame('../twig-is-great/', $generator->generate('article',
            ['author' => 'fabien', 'article' => 'twig-is-great'], UrlGeneratorInterface::RELATIVE_PATH)
        );
        $this->assertSame('../../bernhard/forms-are-great/', $generator->generate('article',
            ['author' => 'bernhard', 'article' => 'forms-are-great'], UrlGeneratorInterface::RELATIVE_PATH)
        );
        $this->assertSame('//bernhard.example.com/app.php/forms-are-great', $generator->generate('host',
            ['author' => 'bernhard', 'article' => 'forms-are-great'], UrlGeneratorInterface::RELATIVE_PATH)
        );
        $this->assertSame('https://example.com/app.php/bernhard/blog', $generator->generate('scheme',
            ['author' => 'bernhard'], UrlGeneratorInterface::RELATIVE_PATH)
        );
        $this->assertSame('../../about', $generator->generate('unrelated',
            [], UrlGeneratorInterface::RELATIVE_PATH)
        );
    }

    public function testAliases()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/foo'));
        $routes->addAlias('b', 'a');
        $routes->addAlias('c', 'b');

        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/foo', $generator->generate('b'));
        $this->assertSame('/app.php/foo', $generator->generate('c'));
    }

    public function testAliasWhichTargetRouteDoesntExist()
    {
        $routes = new RouteCollection();
        $routes->addAlias('d', 'non-existent');

        $this->expectException(RouteNotFoundException::class);

        $this->getGenerator($routes)->generate('d');
    }

    #[IgnoreDeprecations]
    public function testDeprecatedAlias()
    {
        $this->expectUserDeprecationMessage('Since foo/bar 1.0.0: The "b" route alias is deprecated. You should stop using it, as it will be removed in the future.');

        $routes = new RouteCollection();
        $routes->add('a', new Route('/foo'));
        $routes->addAlias('b', 'a')
            ->setDeprecated('foo/bar', '1.0.0', '');

        $this->getGenerator($routes)->generate('b');
    }

    #[IgnoreDeprecations]
    public function testDeprecatedAliasWithCustomMessage()
    {
        $this->expectUserDeprecationMessage('Since foo/bar 1.0.0: foo b.');

        $routes = new RouteCollection();
        $routes->add('a', new Route('/foo'));
        $routes->addAlias('b', 'a')
            ->setDeprecated('foo/bar', '1.0.0', 'foo %alias_id%.');

        $this->getGenerator($routes)->generate('b');
    }

    #[IgnoreDeprecations]
    public function testTargettingADeprecatedAliasShouldTriggerDeprecation()
    {
        $this->expectUserDeprecationMessage('Since foo/bar 1.0.0: foo b.');

        $routes = new RouteCollection();
        $routes->add('a', new Route('/foo'));
        $routes->addAlias('b', 'a')
            ->setDeprecated('foo/bar', '1.0.0', 'foo %alias_id%.');
        $routes->addAlias('c', 'b');

        $this->getGenerator($routes)->generate('c');
    }

    public function testCircularReferenceShouldThrowAnException()
    {
        $routes = new RouteCollection();
        $routes->addAlias('a', 'b');
        $routes->addAlias('b', 'a');

        $this->expectException(RouteCircularReferenceException::class);
        $this->expectExceptionMessage('Circular reference detected for route "b", path: "b -> a -> b".');

        $this->getGenerator($routes)->generate('b');
    }

    public function testDeepCircularReferenceShouldThrowAnException()
    {
        $routes = new RouteCollection();
        $routes->addAlias('a', 'b');
        $routes->addAlias('b', 'c');
        $routes->addAlias('c', 'b');

        $this->expectException(RouteCircularReferenceException::class);
        $this->expectExceptionMessage('Circular reference detected for route "b", path: "b -> c -> b".');

        $this->getGenerator($routes)->generate('b');
    }

    public function testIndirectCircularReferenceShouldThrowAnException()
    {
        $routes = new RouteCollection();
        $routes->addAlias('a', 'b');
        $routes->addAlias('b', 'c');
        $routes->addAlias('c', 'a');

        $this->expectException(RouteCircularReferenceException::class);
        $this->expectExceptionMessage('Circular reference detected for route "a", path: "a -> b -> c -> a".');

        $this->getGenerator($routes)->generate('a');
    }

    #[DataProvider('provideRelativePaths')]
    public function testGetRelativePath($sourcePath, $targetPath, $expectedPath)
    {
        $this->assertSame($expectedPath, UrlGenerator::getRelativePath($sourcePath, $targetPath));
    }

    public static function provideRelativePaths()
    {
        return [
            [
                '/same/dir/',
                '/same/dir/',
                '',
            ],
            [
                '/same/file',
                '/same/file',
                '',
            ],
            [
                '/',
                '/file',
                'file',
            ],
            [
                '/',
                '/dir/file',
                'dir/file',
            ],
            [
                '/dir/file.html',
                '/dir/different-file.html',
                'different-file.html',
            ],
            [
                '/same/dir/extra-file',
                '/same/dir/',
                './',
            ],
            [
                '/parent/dir/',
                '/parent/',
                '../',
            ],
            [
                '/parent/dir/extra-file',
                '/parent/',
                '../',
            ],
            [
                '/a/b/',
                '/x/y/z/',
                '../../x/y/z/',
            ],
            [
                '/a/b/c/d/e',
                '/a/c/d',
                '../../../c/d',
            ],
            [
                '/a/b/c//',
                '/a/b/c/',
                '../',
            ],
            [
                '/a/b/c/',
                '/a/b/c//',
                './/',
            ],
            [
                '/root/a/b/c/',
                '/root/x/b/c/',
                '../../../x/b/c/',
            ],
            [
                '/a/b/c/d/',
                '/a',
                '../../../../a',
            ],
            [
                '/special-chars/sp%20ce/1€/mäh/e=mc²',
                '/special-chars/sp%20ce/1€/<µ>/e=mc²',
                '../<µ>/e=mc²',
            ],
            [
                'not-rooted',
                'dir/file',
                'dir/file',
            ],
            [
                '//dir/',
                '',
                '../../',
            ],
            [
                '/dir/',
                '/dir/file:with-colon',
                './file:with-colon',
            ],
            [
                '/dir/',
                '/dir/subdir/file:with-colon',
                'subdir/file:with-colon',
            ],
            [
                '/dir/',
                '/dir/:subdir/',
                './:subdir/',
            ],
            [
                '/dir/file',
                '/dir/\\\\example.com',
                './\\\\example.com',
            ],
            [
                '/dir/file',
                '/dir/\\/example.com',
                './\\/example.com',
            ],
            [
                '/dir/file',
                '/dir/ //example.com',
                './ //example.com',
            ],
            [
                '/dir/file',
                "/dir/\t//example.com",
                "./\t//example.com",
            ],
        ];
    }

    public function testFragmentsCanBeAppendedToUrls()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));

        $url = $this->getGenerator($routes)->generate('test', ['_fragment' => 'frag ment'], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->assertEquals('/app.php/testing#frag%20ment', $url);

        $url = $this->getGenerator($routes)->generate('test', ['_fragment' => '0'], UrlGeneratorInterface::ABSOLUTE_PATH);
        $this->assertEquals('/app.php/testing#0', $url);
    }

    public function testFragmentsDoNotEscapeValidCharacters()
    {
        $routes = $this->getRoutes('test', new Route('/testing'));
        $url = $this->getGenerator($routes)->generate('test', ['_fragment' => '?/'], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertEquals('/app.php/testing#?/', $url);
    }

    public function testFragmentsCanBeDefinedAsDefaults()
    {
        $routes = $this->getRoutes('test', new Route('/testing', ['_fragment' => 'fragment']));
        $url = $this->getGenerator($routes)->generate('test', [], UrlGeneratorInterface::ABSOLUTE_PATH);

        $this->assertEquals('/app.php/testing#fragment', $url);
    }

    #[DataProvider('provideLookAroundRequirementsInPath')]
    public function testLookRoundRequirementsInPath($expected, $path, $requirement)
    {
        $routes = $this->getRoutes('test', new Route($path, [], ['foo' => $requirement, 'baz' => '.+?']));
        $this->assertSame($expected, $this->getGenerator($routes)->generate('test', ['foo' => 'a/b', 'baz' => 'c/d/e']));
    }

    public static function provideLookAroundRequirementsInPath()
    {
        yield ['/app.php/a/b/b%28ar/c/d/e', '/{foo}/b(ar/{baz}', '.+(?=/b\\(ar/)'];
        yield ['/app.php/a/b/bar/c/d/e', '/{foo}/bar/{baz}', '.+(?!$)'];
        yield ['/app.php/bar/a/b/bam/c/d/e', '/bar/{foo}/bam/{baz}', '(?<=/bar/).+'];
        yield ['/app.php/bar/a/b/bam/c/d/e', '/bar/{foo}/bam/{baz}', '(?<!^).+'];
    }

    public function testUtf8VarName()
    {
        $routes = $this->getRoutes('test', new Route('/foo/{bär}', [], [], ['utf8' => true]));
        $this->assertSame('/app.php/foo/baz', $this->getGenerator($routes)->generate('test', ['bär' => 'baz']));
    }

    public function testQueryParameters()
    {
        $routes = $this->getRoutes('user', new Route('/user/{username}'));
        $url = $this->getGenerator($routes)->generate('user', [
            'username' => 'john',
            'a' => 'foo',
            'b' => 'bar',
            'c' => 'baz',
            '_query' => [
                'a' => '123',
                'd' => '789',
            ],
        ]);
        $this->assertSame('/app.php/user/john?a=123&b=bar&c=baz&d=789', $url);
    }

    public function testQueryParametersDefinedAsDefaultsAreAddedToTheUrl()
    {
        $routes = $this->getRoutes('user', new Route('/user', [
            '_query' => [
                'page' => 1,
                'sort' => 'name',
            ],
        ]));

        $this->assertSame('/app.php/user?page=1&sort=name', $this->getGenerator($routes)->generate('user'));
    }

    public function testQueryParametersCanBeDefinedAsDefaults()
    {
        $routes = $this->getRoutes('user', new Route('/user', [
            '_query' => [
                'page' => 1,
                'sort' => 'name',
            ],
        ]));

        $url = $this->getGenerator($routes)->generate('user', [
            '_query' => [
                'page' => 2,
            ],
        ]);

        $this->assertSame('/app.php/user?page=2&sort=name', $url);
    }

    public function testQueryParametersDefinedAsDefaultsAreOverriddenByParameters()
    {
        $routes = $this->getRoutes('user', new Route('/user', [
            '_query' => [
                'page' => 1,
                'sort' => 'name',
            ],
        ]));

        $url = $this->getGenerator($routes)->generate('user', ['page' => 2]);

        $this->assertSame('/app.php/user?page=2&sort=name', $url);
    }

    public function testQueryParametersDefinedAsDefaultsCanBeRemoved()
    {
        $routes = $this->getRoutes('user', new Route('/user', [
            '_query' => [
                'page' => 1,
            ],
        ]));

        $url = $this->getGenerator($routes)->generate('user', ['_query' => ['page' => null]]);

        $this->assertSame('/app.php/user', $url);
    }

    public function testQueryParametersDefinedAsDefaultsCanBeRemovedByParameters()
    {
        $routes = $this->getRoutes('user', new Route('/user', [
            '_query' => [
                'page' => 1,
                'sort' => 'name',
            ],
        ]));

        $url = $this->getGenerator($routes)->generate('user', ['sort' => null]);

        $this->assertSame('/app.php/user?page=1', $url);
    }

    public function testQueryParametersDefinedAsDefaultsMustBeAnArray()
    {
        $routes = $this->getRoutes('user', new Route('/user', ['_query' => 'page=1']));

        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Default "_query" must be an array of query parameters for route "user".');

        $this->getGenerator($routes)->generate('user');
    }

    public function testRouteHostParameterAndQueryParameterWithSameName()
    {
        $routes = $this->getRoutes('admin_stats', new Route('/admin/stats', requirements: ['domain' => '.+'], host: '{siteCode}.{domain}'));
        $url = $this->getGenerator($routes)->generate('admin_stats', [
            'siteCode' => 'fr',
            'domain' => 'example.com',
            '_query' => [
                'siteCode' => 'us',
            ],
        ], UrlGeneratorInterface::NETWORK_PATH);
        $this->assertSame('//fr.example.com/app.php/admin/stats?siteCode=us', $url);
    }

    public function testRoutePathParameterAndQueryParameterWithSameName()
    {
        $routes = $this->getRoutes('user', new Route('/user/{id}'));
        $url = $this->getGenerator($routes)->generate('user', [
            'id' => '123',
            '_query' => [
                'id' => '456',
            ],
        ]);
        $this->assertSame('/app.php/user/123?id=456', $url);
    }

    public function testQueryParameterCannotSubstituteRouteParameter()
    {
        $routes = $this->getRoutes('user', new Route('/user/{id}'));

        $this->expectException(MissingMandatoryParametersException::class);
        $this->expectExceptionMessage('Some mandatory parameters are missing ("id") to generate a URL for route "user".');

        $this->getGenerator($routes)->generate('user', [
            '_query' => [
                'id' => '456',
            ],
        ]);
    }

    public function testQueryParametersWithScalarValue()
    {
        $routes = $this->getRoutes('user', new Route('/user/{id}'));

        $this->expectException(InvalidParameterException::class);

        $this->getGenerator($routes)->generate('user', [
            'id' => '123',
            '_query' => 'foo',
        ]);
    }

    public function testGenerateWithQueryRequirement()
    {
        $generator = $this->getGenerator($this->getRoutes('products', new Route('/index.php', ['_query' => ['page' => 'products']], ['_query' => ['page' => 'products|categories']])));

        $this->assertSame('/app.php/index.php?page=products', $generator->generate('products'));
        $this->assertSame('/app.php/index.php?page=categories&sort=asc', $generator->generate('products', ['page' => 'categories', 'sort' => 'asc']));
        $this->assertSame('/app.php/index.php?page=categories', $generator->generate('products', ['_query' => ['page' => 'categories']]));
    }

    public function testGenerateWithMissingQueryRequirement()
    {
        $this->expectException(MissingMandatoryParametersException::class);
        $this->expectExceptionMessage('Some mandatory parameters are missing ("page") to generate a URL for route "products".');

        $this->getGenerator($this->getRoutes('products', new Route('/index.php', [], ['_query' => ['page' => 'products']])))->generate('products');
    }

    public function testGenerateWithNullQueryRequirement()
    {
        $this->expectException(MissingMandatoryParametersException::class);
        $this->expectExceptionMessage('Some mandatory parameters are missing ("page") to generate a URL for route "products".');

        $this->getGenerator($this->getRoutes('products', new Route('/index.php', ['_query' => ['page' => 'products']], ['_query' => ['page' => 'products']])))->generate('products', ['page' => null]);
    }

    public function testGenerateWithArrayQueryRequirement()
    {
        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Query parameter "page" for route "products" must match "products" ("array" given) to generate a corresponding URL.');

        $this->getGenerator($this->getRoutes('products', new Route('/index.php', [], ['_query' => ['page' => 'products']])))->generate('products', ['page' => ['products']]);
    }

    public function testGenerateWithInvalidQueryRequirement()
    {
        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Query parameter "page" for route "products" must match "products" ("cart" given) to generate a corresponding URL.');

        $this->getGenerator($this->getRoutes('products', new Route('/index.php', [], ['_query' => ['page' => 'products']])))->generate('products', ['page' => 'cart']);
    }

    public function testGenerateWithInvalidQueryRequirementNonStrict()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Query parameter "{parameter}" for route "{route}" must match "{expected}" ("{given}" given) to generate a corresponding URL.', ['parameter' => 'page', 'route' => 'products', 'expected' => 'products', 'given' => 'cart']);
        $generator = $this->getGenerator($this->getRoutes('products', new Route('/index.php', [], ['_query' => ['page' => 'products']])), [], $logger);

        $generator->setStrictRequirements(false);
        $this->assertSame('', $generator->generate('products', ['page' => 'cart']));

        $generator->setStrictRequirements(null);
        $this->assertSame('/app.php/index.php?page=cart', $generator->generate('products', ['page' => 'cart']));
    }

    public function testGenerateWithQueryRequirementMatchingUtf8CharactersWithoutTheUtf8Option()
    {
        $generator = $this->getGenerator($this->getRoutes('search', new Route('/search', [], ['_query' => ['q' => '\\w+', 'c' => '.']])));

        $this->assertSame('/app.php/search?q=%C3%A9t%C3%A9&c=%C3%A9', $generator->generate('search', ['q' => 'été', 'c' => 'é']));
    }

    public function testGenerateWithQueryRequirementRejectsInvalidUtf8()
    {
        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage("Query parameter \"c\" for route \"search\" must match \".\" (\"\xFF\" given) to generate a corresponding URL.");

        $this->getGenerator($this->getRoutes('search', new Route('/search', [], ['_query' => ['c' => '.']])))->generate('search', ['c' => "\xFF"]);
    }

    public function testGenerateWithQueryRequirementKeepsAValueEqualToARouteDefault()
    {
        $routes = new RouteCollection();
        $routes->add('products', new Route('/index.php', ['page' => 'products'], ['_query' => ['page' => 'products|categories']]));
        $routes->add('catalog', new Route('/catalog.php', ['page' => 'products', '_query' => ['page' => 'categories']], ['_query' => ['page' => 'products|categories']]));
        $generator = $this->getGenerator($routes);

        $this->assertSame('/app.php/index.php?page=products', $generator->generate('products', ['page' => 'products']));
        $this->assertSame('/app.php/catalog.php?page=products', $generator->generate('catalog', ['page' => 'products']));
    }

    public function testGenerateWithQueryRequirementNamedLikeAPathParameter()
    {
        $generator = $this->getGenerator($this->getRoutes('page', new Route('/page/{page}', [], ['_query' => ['page' => 'products']])));

        $this->assertSame('/app.php/page/foo?page=products', $generator->generate('page', ['page' => 'foo', '_query' => ['page' => 'products']]));

        $this->expectException(MissingMandatoryParametersException::class);
        $this->expectExceptionMessage('Some mandatory parameters are missing ("page") to generate a URL for route "page".');

        $generator->generate('page', ['page' => 'products']);
    }

    public function testGenerateWithQueryRequirementChecksBooleansAsTheUrlWritesThem()
    {
        $generator = $this->getGenerator($this->getRoutes('flag', new Route('/flag', [], ['_query' => ['flag' => '0|1']])));

        $this->assertSame('/app.php/flag?flag=0', $generator->generate('flag', ['flag' => false]));
        $this->assertSame('/app.php/flag?flag=1', $generator->generate('flag', ['flag' => true]));
    }

    protected function getGenerator(RouteCollection $routes, array $parameters = [], $logger = null, ?string $defaultLocale = null)
    {
        $context = new RequestContext('/app.php');
        foreach ($parameters as $key => $value) {
            $method = 'set'.$key;
            $context->$method($value);
        }

        return new UrlGenerator($routes, $context, $logger, $defaultLocale);
    }

    protected function getRoutes($name, Route $route)
    {
        $routes = new RouteCollection();
        $routes->add($name, $route);

        return $routes;
    }
}

class StringableObject
{
    public function __toString(): string
    {
        return 'bar';
    }
}

class StringableObjectWithPublicProperty
{
    public $foo = 'property';

    public function __toString(): string
    {
        return 'bar';
    }
}

class NonStringableObject
{
}

class NonStringableObjectWithPublicProperty
{
    public $foo = 'property';
}
