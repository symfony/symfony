<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Bundle\FrameworkBundle\Tests\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * @author Marcin Sikon <marcin.sikon@gmail.com>
 */
class RedirectControllerTest extends TestCase
{
    public function testEmptyRoute()
    {
        $request = new Request();
        $controller = new RedirectController();

        try {
            $controller->redirectAction($request, '', true);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(410, $e->getStatusCode());
        }

        try {
            $controller->redirectAction($request, '', false);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $request = new Request([], [], ['_route_params' => ['route' => '', 'permanent' => true]]);
        try {
            $controller($request);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(410, $e->getStatusCode());
        }

        $request = new Request([], [], ['_route_params' => ['route' => '', 'permanent' => false]]);
        try {
            $controller($request);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    /**
     * @dataProvider provider
     */
    public function testRoute($permanent, $keepRequestMethod, $keepQueryParams, $ignoreAttributes, $expectedCode, $expectedAttributes)
    {
        $request = new Request();

        $route = 'new-route';
        $url = '/redirect-url';
        $attributes = [
            'route' => $route,
            'permanent' => $permanent,
            '_route' => 'current-route',
            '_route_params' => [
                'route' => $route,
                'permanent' => $permanent,
                'additional-parameter' => 'value',
                'ignoreAttributes' => $ignoreAttributes,
                'keepRequestMethod' => $keepRequestMethod,
                'keepQueryParams' => $keepQueryParams,
            ],
        ];

        $request->attributes = new ParameterBag($attributes);

        $router = $this->createMock(UrlGeneratorInterface::class);
        $router
            ->expects($this->exactly(2))
            ->method('generate')
            ->with($this->equalTo($route), $this->equalTo($expectedAttributes))
            ->willReturn($url);

        $controller = new RedirectController($router);

        $returnResponse = $controller->redirectAction($request, $route, $permanent, $ignoreAttributes, $keepRequestMethod, $keepQueryParams);
        $this->assertRedirectUrl($returnResponse, $url);
        $this->assertEquals($expectedCode, $returnResponse->getStatusCode());

        $returnResponse = $controller($request);
        $this->assertRedirectUrl($returnResponse, $url);
        $this->assertEquals($expectedCode, $returnResponse->getStatusCode());
    }

    public static function provider(): array
    {
        return [
            [true, false, false, false, 301, ['additional-parameter' => 'value']],
            [false, false, false, false, 302, ['additional-parameter' => 'value']],
            [false, false, false, true, 302, []],
            [false, false, false, ['additional-parameter'], 302, []],
            [true, true, false, false, 308, ['additional-parameter' => 'value']],
            [false, true, false, false, 307, ['additional-parameter' => 'value']],
            [false, true, false, true, 307, []],
            [false, true, true, ['additional-parameter'], 307, []],
        ];
    }

    public function testEmptyPath()
    {
        $request = new Request();
        $controller = new RedirectController();

        try {
            $controller->urlRedirectAction($request, '', true);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(410, $e->getStatusCode());
        }

        try {
            $controller->urlRedirectAction($request, '', false);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $request = new Request([], [], ['_route_params' => ['path' => '', 'permanent' => true]]);
        try {
            $controller($request);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(410, $e->getStatusCode());
        }

        $request = new Request([], [], ['_route_params' => ['path' => '', 'permanent' => false]]);
        try {
            $controller($request);
            $this->fail('Expected Symfony\Component\HttpKernel\Exception\HttpException to be thrown');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    public function testFullURL()
    {
        $request = new Request();
        $controller = new RedirectController();

        $returnResponse = $controller->urlRedirectAction($request, 'http://foo.bar/');
        $this->assertRedirectUrl($returnResponse, 'http://foo.bar/');
        $this->assertEquals(302, $returnResponse->getStatusCode());

        $request = new Request([], [], ['_route_params' => ['path' => 'http://foo.bar/']]);
        $returnResponse = $controller($request);
        $this->assertRedirectUrl($returnResponse, 'http://foo.bar/');
        $this->assertEquals(302, $returnResponse->getStatusCode());
    }

    public function testFullURLWithMethodKeep()
    {
        $request = new Request();
        $controller = new RedirectController();

        $returnResponse = $controller->urlRedirectAction($request, 'http://foo.bar/', false, null, null, null, true);
        $this->assertRedirectUrl($returnResponse, 'http://foo.bar/');
        $this->assertEquals(307, $returnResponse->getStatusCode());

        $request = new Request([], [], ['_route_params' => ['path' => 'http://foo.bar/', 'keepRequestMethod' => true]]);
        $returnResponse = $controller($request);
        $this->assertRedirectUrl($returnResponse, 'http://foo.bar/');
        $this->assertEquals(307, $returnResponse->getStatusCode());
    }

    public function testProtocolRelative()
    {
        $request = new Request();
        $controller = new RedirectController();

        $returnResponse = $controller->urlRedirectAction($request, '//foo.bar/');
        $this->assertRedirectUrl($returnResponse, 'http://foo.bar/');
        $this->assertSame(302, $returnResponse->getStatusCode());

        $returnResponse = $controller->urlRedirectAction($request, '//foo.bar/', false, 'https');
        $this->assertRedirectUrl($returnResponse, 'https://foo.bar/');
        $this->assertSame(302, $returnResponse->getStatusCode());
    }

    /**
     * @dataProvider providePathWithoutLeadingSlash
     */
    public function testPathWithoutLeadingSlash(string $baseUrl, string $path, string $expectedUrl)
    {
        $request = $this->createRequestObject('http', 'www.example.com', 80, $baseUrl);
        $controller = $this->createRedirectController();

        $this->assertRedirectUrl($controller->urlRedirectAction($request, $path), $expectedUrl);

        $request->attributes = new ParameterBag(['_route_params' => ['path' => $path]]);
        $this->assertRedirectUrl($controller($request), $expectedUrl);
    }

    public static function providePathWithoutLeadingSlash(): iterable
    {
        yield ['', '@foo.bar', 'http://www.example.com/@foo.bar'];
        yield ['', '.foo.bar', 'http://www.example.com/.foo.bar'];
        yield ['/base', 'redirect-path', 'http://www.example.com/base/redirect-path'];
    }

    /**
     * @dataProvider provideUrlWithoutHost
     */
    public function testUrlWithoutHost(string $path, string $expectedUrl)
    {
        $request = $this->createRequestObject('http', 'www.example.com', 80, '');
        $controller = $this->createRedirectController();

        $this->assertRedirectUrl($controller->urlRedirectAction($request, $path), $expectedUrl);
    }

    public static function provideUrlWithoutHost(): iterable
    {
        yield ['https:\\\\foo.bar', 'http://www.example.com/https:\\\\foo.bar'];
        yield ['https:/foo.bar', 'http://www.example.com/https:/foo.bar'];
        yield ['HTTP:foo.bar', 'http://www.example.com/HTTP:foo.bar'];
        yield ['mailto:foo@bar.com', 'mailto:foo@bar.com'];
    }

    /**
     * @dataProvider provideSchemes
     */
    public function testUrlRedirectUsesOnlyHttpOrHttpsSchemes(string $scheme, string $expectedUrl)
    {
        $request = $this->createRequestObject('http', 'www.example.com', 80, '');
        $controller = $this->createRedirectController();

        $this->assertRedirectUrl($controller->urlRedirectAction($request, '/home', false, $scheme), $expectedUrl);

        $request->attributes = new ParameterBag(['_route_params' => ['path' => '/home', 'scheme' => $scheme]]);
        $this->assertRedirectUrl($controller($request), $expectedUrl);
    }

    public static function provideSchemes(): iterable
    {
        yield ['https', 'https://www.example.com/home'];
        yield ['HTTPS', 'https://www.example.com/home'];
        yield ['https:evil.example#', 'http://www.example.com/home'];
        yield ['javascript', 'http://www.example.com/home'];
        yield ['', 'http://www.example.com/home'];
    }

    public function testUrlRedirectDefaultPorts()
    {
        $host = 'www.example.com';
        $baseUrl = '/base';
        $path = '/redirect-path';
        $httpPort = 1080;
        $httpsPort = 1443;

        $expectedUrl = "https://$host:$httpsPort$baseUrl$path";
        $request = $this->createRequestObject('http', $host, $httpPort, $baseUrl);
        $controller = $this->createRedirectController(null, $httpsPort);
        $returnValue = $controller->urlRedirectAction($request, $path, false, 'https');
        $this->assertRedirectUrl($returnValue, $expectedUrl);
        $request->attributes = new ParameterBag(['_route_params' => ['path' => $path, 'scheme' => 'https']]);
        $returnValue = $controller($request);
        $this->assertRedirectUrl($returnValue, $expectedUrl);

        $expectedUrl = "http://$host:$httpPort$baseUrl$path";
        $request = $this->createRequestObject('https', $host, $httpPort, $baseUrl);
        $controller = $this->createRedirectController($httpPort);
        $returnValue = $controller->urlRedirectAction($request, $path, false, 'http');
        $this->assertRedirectUrl($returnValue, $expectedUrl);
        $request->attributes = new ParameterBag(['_route_params' => ['path' => $path, 'scheme' => 'http']]);
        $returnValue = $controller($request);
        $this->assertRedirectUrl($returnValue, $expectedUrl);
    }

    public static function urlRedirectProvider(): array
    {
        return [
            // Standard ports
            ['http',  null, null,  'http',  80,   ''],
            ['http',  80,   null,  'http',  80,   ''],
            ['https', null, null,  'http',  80,   ''],
            ['https', 80,   null,  'http',  80,   ''],

            ['http',  null,  null, 'https', 443,  ''],
            ['http',  null,  443,  'https', 443,  ''],
            ['https', null,  null, 'https', 443,  ''],
            ['https', null,  443,  'https', 443,  ''],

            // Non-standard ports
            ['http',  null,  null, 'http',  8080, ':8080'],
            ['http',  4080,  null, 'http',  8080, ':4080'],
            ['http',  80,    null, 'http',  8080, ''],
            ['https', null,  null, 'http',  8080, ''],
            ['https', null,  8443, 'http',  8080, ':8443'],
            ['https', null,  443,  'http',  8080, ''],

            ['https', null,  null, 'https', 8443, ':8443'],
            ['https', null,  4443, 'https', 8443, ':4443'],
            ['https', null,  443,  'https', 8443, ''],
            ['http',  null,  null, 'https', 8443, ''],
            ['http',  8080,  4443, 'https', 8443, ':8080'],
            ['http',  80,    4443, 'https', 8443, ''],
        ];
    }

    /**
     * @dataProvider urlRedirectProvider
     */
    public function testUrlRedirect($scheme, $httpPort, $httpsPort, $requestScheme, $requestPort, $expectedPort)
    {
        $host = 'www.example.com';
        $baseUrl = '/base';
        $path = '/redirect-path';
        $expectedUrl = "$scheme://$host$expectedPort$baseUrl$path";

        $request = $this->createRequestObject($requestScheme, $host, $requestPort, $baseUrl);
        $controller = $this->createRedirectController();

        $returnValue = $controller->urlRedirectAction($request, $path, false, $scheme, $httpPort, $httpsPort);
        $this->assertRedirectUrl($returnValue, $expectedUrl);

        $request->attributes = new ParameterBag(['_route_params' => ['path' => $path, 'scheme' => $scheme, 'httpPort' => $httpPort, 'httpsPort' => $httpsPort]]);
        $returnValue = $controller($request);
        $this->assertRedirectUrl($returnValue, $expectedUrl);
    }

    public static function pathQueryParamsProvider(): array
    {
        return [
            ['http://www.example.com/base/redirect-path', '/redirect-path',  ''],
            ['http://www.example.com/base/redirect-path?foo=bar', '/redirect-path?foo=bar',  ''],
            ['http://www.example.com/base/redirect-path?f.o=bar', '/redirect-path', 'f.o=bar'],
            ['http://www.example.com/base/redirect-path?f.o=bar&a.c=example', '/redirect-path?f.o=bar', 'a.c=example'],
            ['http://www.example.com/base/redirect-path?f.o=bar&a.c=example&b.z=def', '/redirect-path?f.o=bar', 'a.c=example&b.z=def'],
        ];
    }

    /**
     * @dataProvider pathQueryParamsProvider
     */
    public function testPathQueryParams($expectedUrl, $path, $queryString)
    {
        $scheme = 'http';
        $host = 'www.example.com';
        $baseUrl = '/base';
        $port = 80;

        $request = $this->createRequestObject($scheme, $host, $port, $baseUrl, $queryString);

        $controller = $this->createRedirectController();

        $returnValue = $controller->urlRedirectAction($request, $path, false, $scheme, $port, null);
        $this->assertRedirectUrl($returnValue, $expectedUrl);

        $request->attributes = new ParameterBag(['_route_params' => ['path' => $path, 'scheme' => $scheme, 'httpPort' => $port]]);
        $returnValue = $controller($request);
        $this->assertRedirectUrl($returnValue, $expectedUrl);
    }

    public function testRedirectWithQuery()
    {
        $scheme = 'http';
        $host = 'www.example.com';
        $baseUrl = '/base';
        $port = 80;

        $request = $this->createRequestObject($scheme, $host, $port, $baseUrl, 'b.se=zaza&f[%2525][%26][%3D][p.c]=d');
        $request->attributes = new ParameterBag(['_route_params' => ['base2' => 'zaza']]);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects($this->exactly(2))
             ->method('generate')
             ->willReturn('/test?b.se=zaza&base2=zaza&f[%2525][%26][%3D][p.c]=d')
             ->with('/test', ['b.se' => 'zaza', 'base2' => 'zaza', 'f' => ['%25' => ['&' => ['=' => ['p.c' => 'd']]]]], UrlGeneratorInterface::ABSOLUTE_URL);

        $controller = new RedirectController($urlGenerator);
        $this->assertRedirectUrl($controller->redirectAction($request, '/test', false, false, false, true), '/test?b.se=zaza&base2=zaza&f[%2525][%26][%3D][p.c]=d');

        $request->attributes->set('_route_params', ['base2' => 'zaza', 'route' => '/test', 'ignoreAttributes' => false, 'keepRequestMethod' => false, 'keepQueryParams' => true]);
        $this->assertRedirectUrl($controller($request), '/test?b.se=zaza&base2=zaza&f[%2525][%26][%3D][p.c]=d');
    }

    public function testRedirectWithQueryWithRouteParamsOveriding()
    {
        $scheme = 'http';
        $host = 'www.example.com';
        $baseUrl = '/base';
        $port = 80;

        $request = $this->createRequestObject($scheme, $host, $port, $baseUrl, 'b.se=zaza');
        $request->attributes = new ParameterBag(['_route_params' => ['b.se' => 'zouzou']]);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects($this->exactly(2))->method('generate')->willReturn('/test?b.se=zouzou')->with('/test', ['b.se' => 'zouzou'], UrlGeneratorInterface::ABSOLUTE_URL);

        $controller = new RedirectController($urlGenerator);
        $this->assertRedirectUrl($controller->redirectAction($request, '/test', false, false, false, true), '/test?b.se=zouzou');

        $request->attributes->set('_route_params', ['b.se' => 'zouzou', 'route' => '/test', 'ignoreAttributes' => false, 'keepRequestMethod' => false, 'keepQueryParams' => true]);
        $this->assertRedirectUrl($controller($request), '/test?b.se=zouzou');
    }

    /**
     * @dataProvider provideKeptQueryParamsChoosingTheHost
     */
    public function testKeptQueryParamsCannotChooseTheHost(string $host, array $requirements, string $queryString, ?bool $strictRequirements, string $expectedUrl, string $path = '/')
    {
        $routes = new RouteCollection();
        $routes->add('target', new Route($path, ['domain' => 'example.com', 'brand' => 'example'], $requirements, [], $host));

        $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'www.example.com'));
        $generator->setStrictRequirements($strictRequirements);

        $request = $this->createRequestObject('http', 'www.example.com', 80, '', $queryString);
        $request->attributes->set('_route_params', []);

        $controller = new RedirectController(new RedirectControllerRouter($generator));

        $this->assertRedirectUrl($controller->redirectAction($request, 'target', false, false, false, true), $expectedUrl);
    }

    public static function provideKeptQueryParamsChoosingTheHost(): iterable
    {
        // a host placeholder without a requirement takes any label, whatever strict_requirements is set to
        yield 'no requirement, strict' => ['{brand}.com', [], 'brand=attacker', true, 'http://example.com/'];
        yield 'no requirement, lax' => ['{brand}.com', [], 'brand=attacker', false, 'http://example.com/'];
        yield 'no requirement, unchecked' => ['{brand}.com', [], 'brand=attacker', null, 'http://example.com/'];
        yield 'digits' => ['{brand}.com', [], 'brand=2130706433', null, 'http://example.com/'];

        // with a requirement, the check is skipped when strict_requirements is null
        yield 'requirement, unchecked' => ['m.{domain}', ['domain' => 'example\\.com'], 'domain=attacker.test', null, 'http://m.example.com/'];
        yield 'requirement, strict' => ['{brand}.com', ['brand' => '[a-z]{1,8}'], 'brand=attacker', true, 'http://example.com/'];

        yield 'IPv4-mapped IPv6 literal, unchecked' => ['{domain}', ['domain' => '.+'], 'domain=[::ffff:185.199.108.153]', null, 'http://example.com/'];
        yield 'IPv4-mapped IPv6 literal, strict' => ['{domain}', ['domain' => '.+'], 'domain=[::ffff:185.199.108.153]', true, 'http://example.com/'];
        yield 'NAT64 IPv6 literal' => ['{domain}', [], 'domain=[64:ff9b::185.199.108.153]', null, 'http://example.com/'];
        yield 'unspecified IPv6 literal' => ['{domain}', [], 'domain=[::]', null, 'http://example.com/'];
        yield 'requirement rejects alternate values' => ['{domain}', ['domain' => 'example\\.com|[a-z]+[1-8]\\.[a-z.]+'], 'domain=evil8.example', true, 'http://example.com/'];

        // a query parameter that the host of the target route does not use is kept
        yield 'unrelated param' => ['m.{domain}', ['domain' => 'example\\.com'], 'utm_source=mail', null, 'http://m.example.com/?utm_source=mail'];
        yield 'unrelated param and host param' => ['m.{domain}', ['domain' => 'example\\.com'], 'domain=attacker.test&utm_source=mail', null, 'http://m.example.com/?utm_source=mail'];
        yield 'unrelated param found in the host' => ['m.{domain}', [], 'utm_source=example', null, 'http://m.example.com/?utm_source=example'];

        // the query string can still fill a mandatory placeholder of the path, even one found in the host
        yield 'mandatory path placeholder' => ['m.{domain}', ['id' => '\\d+'], 'domain=attacker.test&id=5', null, 'http://m.example.com/post/5', '/post/{id}'];
        yield 'path placeholder found in the host' => ['m.{domain}', ['domain' => 'example\\.com', 'section' => '[a-z]+'], 'section=example', true, 'http://m.example.com/example', '/{section}'];
    }

    public function testKeptQueryParamsCannotFillAHostPlaceholderWithoutDefault()
    {
        $routes = new RouteCollection();
        $routes->add('target', new Route('/', [], [], [], '{tenant}.example.com'));

        $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'www.example.com'));

        $request = $this->createRequestObject('http', 'www.example.com', 80, '', 'tenant=attacker');
        $request->attributes->set('_route_params', []);

        $controller = new RedirectController(new RedirectControllerRouter($generator));

        $this->expectException(MissingMandatoryParametersException::class);

        $controller->redirectAction($request, 'target', false, false, false, true);
    }

    /**
     * @dataProvider provideKeptQueryParamsThatCannotGenerateAUrl
     */
    public function testKeptQueryParamsThatCannotGenerateAUrl(string $queryString, ?bool $strictRequirements)
    {
        $routes = new RouteCollection();
        $routes->add('target', new Route('/post/{id}', [], ['id' => '\\d+']));

        $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'www.example.com'));
        $generator->setStrictRequirements($strictRequirements);

        $request = $this->createRequestObject('http', 'www.example.com', 80, '', $queryString);
        $request->attributes->set('_route_params', []);

        $controller = new RedirectController(new RedirectControllerRouter($generator));

        try {
            $controller->redirectAction($request, 'target', false, false, false, true);
            $this->fail('An HttpException should be thrown.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    public static function provideKeptQueryParamsThatCannotGenerateAUrl(): iterable
    {
        yield 'requirement, strict' => ['id=abc', true];
        yield 'requirement, lax' => ['id=abc', false];
    }

    /**
     * @dataProvider provideKeptQueryParamsFillingThePath
     */
    public function testKeptQueryParamsStillFillThePath(string $path, array $defaults, array $requirements, string $queryString, string $expectedUrl)
    {
        $routes = new RouteCollection();
        $routes->add('target', new Route($path, $defaults, $requirements));

        $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'www.example.com'));

        $request = $this->createRequestObject('http', 'www.example.com', 80, '', $queryString);
        $request->attributes->set('_route_params', []);

        $controller = new RedirectController(new RedirectControllerRouter($generator));

        $this->assertRedirectUrl($controller->redirectAction($request, 'target', false, false, false, true), $expectedUrl);
    }

    public static function provideKeptQueryParamsFillingThePath(): iterable
    {
        // a mandatory placeholder of the target route is still filled from the query string
        yield 'mandatory' => ['/post/{id}', [], ['id' => '\\d+'], 'id=5', 'http://www.example.com/post/5'];
        yield 'with a default' => ['/post/{id}', ['id' => '1'], ['id' => '\\d+'], 'id=5', 'http://www.example.com/post/5'];
        yield 'and an unrelated param' => ['/post/{id}', [], ['id' => '\\d+'], 'id=5&utm_source=mail', 'http://www.example.com/post/5?utm_source=mail'];
        yield 'locale' => ['/{_locale}/home', ['_locale' => 'en'], ['_locale' => 'en|fr'], '_locale=fr', 'http://www.example.com/fr/home'];
    }

    /**
     * @dataProvider provideParamsSelectingALocalizedRoute
     */
    public function testParamsSelectingALocalizedRoute(array $hosts, string $queryString, string $expectedUrl, array $routeParams = [])
    {
        $routes = new RouteCollection();
        foreach (['en' => '/about', 'fr' => '/a-propos', 'fr_CA' => '/a-propos-ca'] as $locale => $path) {
            $routes->add('target.'.$locale, new Route($path, ['_locale' => $locale, '_canonical_route' => 'target', 'market' => 'com'], ['_locale' => $locale], [], $hosts[$locale]));
        }

        $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'www.example.com'), null, 'en');
        $generator->setStrictRequirements(null);

        $request = $this->createRequestObject('http', 'www.example.com', 80, '', $queryString);
        $request->attributes->set('_route_params', $routeParams);

        $controller = new RedirectController(new RedirectControllerRouter($generator));

        $this->assertRedirectUrl($controller->redirectAction($request, 'target', false, false, false, true), $expectedUrl);
    }

    public static function provideParamsSelectingALocalizedRoute(): iterable
    {
        $localeInHost = ['en' => 'example.{_locale}', 'fr' => 'example.{_locale}', 'fr_CA' => 'example.{_locale}'];
        $hostPerLocale = ['en' => 'www.example.com', 'fr' => 'www.example.fr', 'fr_CA' => 'www.example.ca'];
        $hostPerMarket = ['en' => 'shop.example.{market}', 'fr' => '{_locale}.example.com', 'fr_CA' => '{_locale}.example.com'];

        yield 'locale in the host' => [$localeInHost, '_locale=fr', 'http://example.fr/a-propos'];
        yield 'locale with a suffix in the host' => [$localeInHost, '_locale=fr_attacker.test', 'http://example.fr/a-propos'];
        yield 'locale left to the default one in the host' => [$localeInHost, '_locale=0', 'http://example.en/about'];
        yield 'regional locale in the host' => [$localeInHost, '_locale=fr_CA', 'http://example.fr_CA/a-propos-ca'];
        yield 'regional locale with a suffix in the host' => [$localeInHost, '_locale=fr_CA_attacker.test', 'http://example.fr/a-propos'];
        yield 'host per locale' => [$hostPerLocale, '_locale=fr', 'http://www.example.fr/a-propos'];
        yield 'host per locale, locale with a region' => [$hostPerLocale, '_locale=fr_FR', 'http://www.example.fr/a-propos'];
        yield 'host per regional locale' => [$hostPerLocale, '_locale=fr_CA', 'http://www.example.ca/a-propos-ca'];
        yield 'host placeholder of the default locale' => [$hostPerMarket, 'market=attacker.test', 'http://shop.example.com/about'];
        yield 'host placeholder of another locale' => [$hostPerMarket, '_locale=fr_FR&market=attacker.test', 'http://fr.example.com/a-propos?market=attacker.test'];
        yield 'locale of the source route with a suffix' => [$localeInHost, '', 'http://example.fr/a-propos', ['_locale' => 'fr_attacker.test']];
        yield 'locale of the source route with a suffix, and a query string' => [$localeInHost, 'utm_source=mail', 'http://example.fr/a-propos?utm_source=mail', ['_locale' => 'fr_attacker.test']];
    }

    public function testKeptQueryParamsAreCheckedAgainWhenOneIsLeftOut()
    {
        $routes = new RouteCollection();
        $routes->add('target', new Route('/shop', ['market' => 'com'], [], [], 'shop.example.{market}'));
        $routes->add('target.fr', new Route('/boutique', ['_locale' => 'fr', '_canonical_route' => 'target'], ['_locale' => 'fr'], [], '{_locale}.example.com'));

        $generator = new UrlGenerator($routes, new RequestContext('', 'GET', 'www.example.com'), null, 'en');
        $generator->setStrictRequirements(null);

        $request = $this->createRequestObject('http', 'www.example.com', 80, '', '_locale=fr&market=attacker.test&utm_source=mail');
        $request->attributes->set('_route_params', []);

        $controller = new RedirectController(new RedirectControllerRouter($generator));

        $this->assertRedirectUrl($controller->redirectAction($request, 'target', false, false, false, true), 'http://shop.example.com/shop?utm_source=mail');
    }

    public function testKeptQueryParamsCannotChooseTheHostWithBytesParseUrlReplaces()
    {
        $generator = $this->createStub(UrlGeneratorInterface::class);
        $generator->method('generate')->willReturnCallback(function (string $name, array $parameters) {
            return 'http://m.'.($parameters['domain'] ?? 'example.com').'/';
        });

        // parse_url() replaces control characters with "_", and more bytes depending on the locale
        $request = $this->createRequestObject('http', 'www.example.com', 80, '', 'domain=attacker.test%09');
        $request->attributes->set('_route_params', []);

        $controller = new RedirectController($generator);

        $this->assertRedirectUrl($controller->redirectAction($request, 'target', false, false, false, true), 'http://m.example.com/');
    }

    public function testMissingPathOrRouteParameter()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The parameter "path" or "route" is required to configure the redirect action in "_redirect" routing configuration.');

        (new RedirectController())(new Request([], [], ['_route' => '_redirect']));
    }

    public function testAmbiguousPathAndRouteParameter()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous redirection settings, use the "path" or "route" parameter, not both: "/foo" and "bar" found respectively in "_redirect" routing configuration.');

        (new RedirectController())(new Request([], [], ['_route' => '_redirect', '_route_params' => ['path' => '/foo', 'route' => 'bar']]));
    }

    private function createRequestObject($scheme, $host, $port, $baseUrl, $queryString = '')
    {
        if ('' !== $queryString) {
            parse_str($queryString, $query);
        } else {
            $query = [];
        }

        return new Request($query, [], [], [], [], [
            'HTTPS' => 'https' === $scheme,
            'HTTP_HOST' => $host.($port ? ':'.$port : ''),
            'SERVER_PORT' => $port,
            'SCRIPT_FILENAME' => $baseUrl,
            'REQUEST_URI' => $baseUrl,
            'QUERY_STRING' => $queryString,
        ]);
    }

    private function createRedirectController($httpPort = null, $httpsPort = null)
    {
        return new RedirectController(null, $httpPort, $httpsPort);
    }

    private function assertRedirectUrl(Response $returnResponse, $expectedUrl)
    {
        $this->assertTrue($returnResponse->isRedirect($expectedUrl), "Expected: $expectedUrl\nGot:      ".$returnResponse->headers->get('Location'));
    }
}

class RedirectControllerRouter implements RouterInterface
{
    private $generator;

    public function __construct(UrlGeneratorInterface $generator)
    {
        $this->generator = $generator;
    }

    public function getRouteCollection(): RouteCollection
    {
        throw new \LogicException('Loading the routes on each redirection is too slow.');
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return $this->generator->generate($name, $parameters, $referenceType);
    }

    public function match(string $pathinfo): array
    {
        throw new \LogicException('Not implemented.');
    }

    public function setContext(RequestContext $context): void
    {
        $this->generator->setContext($context);
    }

    public function getContext(): RequestContext
    {
        return $this->generator->getContext();
    }
}
