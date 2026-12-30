<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\FilterExpression;
use Twig\Source;

class RoutingExtensionTest extends TestCase
{
    #[DataProvider('getEscapingTemplates')]
    public function testEscaping($template, $mustBeEscaped)
    {
        $twig = new Environment(new ArrayLoader(), ['debug' => true, 'cache' => false, 'autoescape' => 'html', 'optimizations' => 0]);
        $twig->addExtension(new RoutingExtension($this->createStub(UrlGeneratorInterface::class)));

        $nodes = $twig->parse($twig->tokenize(new Source($template, '')));

        $this->assertSame($mustBeEscaped, $nodes->getNode('body')->getNode(0)->getNode('expr') instanceof FilterExpression);
    }

    public static function getEscapingTemplates()
    {
        return [
            ['{{ path("foo") }}', false],
            ['{{ path("foo", {}) }}', false],
            ['{{ path("foo", { foo: "foo" }) }}', false],
            ['{{ path("foo", foo) }}', true],
            ['{{ path("foo", { foo: foo }) }}', true],
            ['{{ path("foo", { foo: ["foo", "bar"] }) }}', true],
            ['{{ path("foo", { foo: "foo", bar: "bar" }) }}', true],

            ['{{ path(name = "foo", parameters = {}) }}', false],
            ['{{ path(name = "foo", parameters = { foo: "foo" }) }}', false],
            ['{{ path(name = "foo", parameters = foo) }}', true],
            ['{{ path(name = "foo", parameters = { foo: ["foo", "bar"] }) }}', true],
            ['{{ path(name = "foo", parameters = { foo: foo }) }}', true],
            ['{{ path(name = "foo", parameters = { foo: "foo", bar: "bar" }) }}', true],
        ];
    }

    #[DataProvider('provideCurrentPaths')]
    public function testCurrentPath(string $uri, array $parameters, string $expected)
    {
        $requestStack = new RequestStack([$this->createMatchedRequest($uri)]);

        $this->assertSame($expected, $this->createExtension($requestStack)->getCurrentPath($parameters));
    }

    public static function provideCurrentPaths(): iterable
    {
        yield 'no change' => ['/shop/shoes?sort=price&page=2', [], '/shop/shoes?sort=price&page=2'];
        yield 'no query string' => ['/shop/shoes', [], '/shop/shoes'];
        yield 'replace a query parameter' => ['/shop/shoes?sort=price&page=2', ['page' => 3], '/shop/shoes?sort=price&page=3'];
        yield 'add a query parameter' => ['/shop/shoes?sort=price', ['page' => 2], '/shop/shoes?sort=price&page=2'];
        yield 'remove a query parameter' => ['/shop/shoes?sort=price&page=2', ['page' => null], '/shop/shoes?sort=price'];
        yield 'remove a missing query parameter' => ['/shop/shoes?sort=price', ['page' => null], '/shop/shoes?sort=price'];
        yield 'replace an array' => ['/shop/shoes?color[]=red&color[]=blue', ['color' => ['green']], '/shop/shoes?color%5B0%5D=green'];
        yield 'replace a route parameter' => ['/shop/shoes?sort=price', ['category' => 'hats'], '/shop/hats?sort=price'];
        yield 'replace an optional route parameter' => ['/news/2?sort=date', ['page' => 3], '/news/3?sort=date'];
        yield 'remove an optional route parameter' => ['/news/2?sort=date', ['page' => null], '/news?sort=date'];
        yield 'replace a route parameter and drop the query parameter of the same name' => ['/shop/shoes?category=hats&page=2', ['category' => 'bags'], '/shop/bags?page=2'];
        yield 'replace a route parameter that is not in the path' => ['/list?page=2&sort=date', ['page' => 3], '/list?page=3&sort=date'];
        yield 'reset a route parameter that is not in the path' => ['/list?page=2&sort=date', ['page' => 1], '/list?sort=date'];
        yield 'remove a route parameter that is not in the path' => ['/list?page=2&sort=date', ['page' => null], '/list?sort=date'];
        yield 'change the "_query" parameter' => ['/shop/shoes?sort=price&page=2', ['_query' => ['page' => 3]], '/shop/shoes?sort=price&page=3'];
        yield 'remove a query parameter named like a route parameter' => ['/shop/shoes?category=hats', ['_query' => ['category' => null]], '/shop/shoes'];
        yield 'add a fragment' => ['/shop/shoes?page=2', ['_fragment' => 'list'], '/shop/shoes?page=2#list'];
        yield 'query parameter named like a route parameter' => ['/shop/shoes?category=hats', ['page' => 2], '/shop/shoes?category=hats&page=2'];
        yield 'array named like a route parameter' => ['/shop/shoes?category[]=hats', [], '/shop/shoes?category%5B0%5D=hats'];
        yield 'query parameter named "_query"' => ['/shop/shoes?_query=1', ['page' => 2], '/shop/shoes?_query=1&page=2'];
        yield 'keep a query parameter set by the route' => ['/sale', ['page' => 2], '/sale?sort=price&page=2'];
        yield 'remove a query parameter set by the route' => ['/sale?sort=name', ['sort' => null], '/sale'];
        yield 'localized route' => ['/fr/panier?page=2', ['page' => 3], '/fr/panier?page=3'];
        yield 'change the locale' => ['/fr/panier?page=2', ['_locale' => 'en'], '/en/cart?page=2'];
    }

    public function testCurrentPathUsesTheMainRequest()
    {
        $requestStack = new RequestStack([$this->createMatchedRequest('/shop/shoes?page=2'), new Request()]);

        $this->assertSame('/shop/shoes?page=3', $this->createExtension($requestStack)->getCurrentPath(['page' => 3]));
    }

    public function testCurrentPathIsEscaped()
    {
        $twig = new Environment(new ArrayLoader(['index' => '<a href="{{ current_path({page: 3}) }}">']), ['cache' => false, 'autoescape' => 'html']);
        $twig->addExtension($this->createExtension(new RequestStack([$this->createMatchedRequest('/shop/shoes?sort="><script>&page=2')])));

        $this->assertSame('<a href="/shop/shoes?sort=%22%3E%3Cscript%3E&amp;page=3">', $twig->render('index'));
    }

    #[DataProvider('provideRequestStacksWithoutRoute')]
    public function testCurrentPathWithoutMatchedRoute(RequestStack $requestStack)
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The "current_path()" function can only be used when the main request matched a route.');

        $this->createExtension($requestStack)->getCurrentPath();
    }

    public static function provideRequestStacksWithoutRoute(): iterable
    {
        yield 'no request' => [new RequestStack()];
        yield 'no matched route' => [new RequestStack([new Request()])];
    }

    public function testCurrentPathWithoutRequestStack()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "current_path()" function requires an instance of "Symfony\Component\HttpFoundation\RequestStack".');

        $this->createExtension(null)->getCurrentPath();
    }

    private function createExtension(?RequestStack $requestStack): RoutingExtension
    {
        return new RoutingExtension(new UrlGenerator($this->createRoutes(), new RequestContext()), $requestStack);
    }

    private function createMatchedRequest(string $uri): Request
    {
        $request = Request::create($uri);
        $parameters = (new UrlMatcher($this->createRoutes(), new RequestContext()))->match($request->getPathInfo());
        $request->attributes->add($parameters);
        unset($parameters['_route']);
        $request->attributes->set('_route_params', $parameters);

        return $request;
    }

    private function createRoutes(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('shop', new Route('/shop/{category}'));
        $routes->add('news', new Route('/news/{page}', ['page' => 1]));
        $routes->add('list', new Route('/list', ['page' => 1]));
        $routes->add('sale', new Route('/sale', ['_query' => ['sort' => 'price']]));
        foreach (['en' => '/en/cart', 'fr' => '/fr/panier'] as $locale => $path) {
            $routes->add('cart.'.$locale, new Route($path, ['_locale' => $locale, '_canonical_route' => 'cart'], ['_locale' => $locale]));
        }

        return $routes;
    }
}
