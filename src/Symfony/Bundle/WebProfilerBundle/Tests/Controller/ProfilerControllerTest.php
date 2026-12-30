<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\WebProfilerBundle\Controller\ProfilerController;
use Symfony\Bundle\WebProfilerBundle\Csp\ContentSecurityPolicyHandler;
use Symfony\Bundle\WebProfilerBundle\Csp\NonceGenerator;
use Symfony\Bundle\WebProfilerBundle\Tests\Functional\WebProfilerBundleKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\DataCollector\DumpDataCollector;
use Symfony\Component\HttpKernel\DataCollector\ExceptionDataCollector;
use Symfony\Component\HttpKernel\DataCollector\RequestDataCollector;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\LoaderInterface;

class ProfilerControllerTest extends WebTestCase
{
    public function testHomeActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->homeAction();
    }

    public function testHomeActionRedirect()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/_profiler/');

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertSame('/_profiler/empty/search/results?limit=10', $client->getResponse()->getTargetUrl());
    }

    public function testPanelActionWithLatestTokenWhenNoTokensExist()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/_profiler/latest');

        $this->assertStringContainsString('No profiles found.', $client->getResponse()->getContent());
    }

    public function testPanelActionWithLatestToken()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/');
        $client->request('GET', '/_profiler/latest');

        $this->assertStringContainsString('kernel::homepageController', $client->getResponse()->getContent());
    }

    public function testPanelActionWithoutValidToken()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/_profiler/this-token-does-not-exist');

        $this->assertStringContainsString('Token &quot;this-token-does-not-exist&quot; not found.', $client->getResponse()->getContent());
    }

    public function testPanelActionWithWrongPanel()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/');
        $client->request('GET', '/_profiler/latest?panel=this-panel-does-not-exist');

        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testProfilerPageDoesNotDisableCspOfLaterRequests()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);
        $client->disableReboot();

        $client->request('GET', '/_profiler/latest');
        $client->request('GET', '/csp');

        $this->assertTrue($client->getResponse()->headers->has('Content-Security-Policy'));
    }

    public function testPanelActionWithValidPanelAndToken()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/');
        $crawler = $client->request('GET', '/_profiler/latest?panel=router');

        $this->assertSame('_', $crawler->filter('.metrics .metric .value')->eq(0)->text());
    }

    #[DataProvider('provideRefererLinks')]
    public function testPanelActionLinksToHttpRefererOnly(string $referer, bool $isLinked)
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('POST', '/', [], [], ['HTTP_REFERER' => $referer]);
        $crawler = $client->request('GET', '/_profiler/latest');

        $this->assertCount($isLinked ? 1 : 0, $crawler->filter('a.referer'));
    }

    public static function provideRefererLinks(): iterable
    {
        yield ['http://localhost/form', true];
        yield ['HTTPS://localhost/form', true];
        yield ['javascript:alert(1)', false];
        yield [' javascript:alert(1)', false];
    }

    #[DataProvider('provideRedirectLocations')]
    public function testToolbarRedirectLinksToHttpLocationOnly(string $location, bool $isLinked)
    {
        $kernel = new WebProfilerBundleKernel(true);
        $client = new KernelBrowser($kernel);

        $crawler = $client->request('GET', '/redirect', ['location' => $location]);

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $links = $crawler->filter('.block-exception a');
        if ($isLinked) {
            $this->assertCount(1, $links);
        }
        foreach ($links as $link) {
            $this->assertSame(1, preg_match('{^(https?://|/)}i', $link->getAttribute('href')));
        }
    }

    public static function provideRedirectLocations(): iterable
    {
        yield ['http://localhost/target', true];
        yield ['/target', true];
        yield ['javascript:alert(1)', false];
        yield ['javascript://%0aalert(1)', false];
    }

    #[DataProvider('provideDumpNonceRendering')]
    public function testStoredDumpsUseTheCurrentResponseNonces(bool $toolbar, bool $withCsp)
    {
        $collector = new DumpDataCollector();
        $collector->setNonce('old-script', 'old-style');
        $collector->dump((new VarCloner())->cloneVar('dumped value'));
        $profile = new Profile('token');
        $profile->addCollector(unserialize(serialize($collector)));
        $profiler = $this->createStub(Profiler::class);
        $profiler->method('loadProfile')->willReturn($profile);
        $profiler->method('has')->willReturn(true);
        $template = '{{ profile.getCollector("dump").dumps("html")[0].data|raw }}';
        $twig = new Environment(new ArrayLoader([
            '@WebProfiler/Profiler/toolbar.html.twig' => $template,
            'dump.html.twig' => $template,
        ]));
        $controller = $this->createController($profiler, $twig, $withCsp, [['dump', 'dump.html.twig']]);
        $request = new Request();
        $request->headers->set('X-SymfonyProfiler-Script-Nonce', 'current-script');
        $request->headers->set('X-SymfonyProfiler-Style-Nonce', 'current-style');

        $response = $toolbar ? $controller->toolbarAction($request, 'token') : $controller->panelAction($request, 'token');

        $this->assertStringContainsString($withCsp ? '<script nonce="current-script">' : '<script>', $response->getContent());
        $this->assertStringContainsString($withCsp ? '<style nonce="current-style">' : '<style>', $response->getContent());
        $this->assertStringNotContainsString('old-script', $response->getContent());
        $this->assertStringNotContainsString('old-style', $response->getContent());
    }

    public static function provideDumpNonceRendering(): iterable
    {
        yield [true, true];
        yield [false, true];
        yield [true, false];
        yield [false, false];
    }

    public function testToolbarIsLoadedWithTheNoncesOfThePage()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/');
        $content = $client->getResponse()->getContent();

        $this->assertSame(1, preg_match('/<script nonce="([^"]+)"/', $content, $scriptNonce));
        $this->assertSame(1, preg_match('/<link rel="stylesheet" nonce="([^"]+)"/', $content, $styleNonce));

        $this->assertStringContainsString("xhr.setRequestHeader('X-SymfonyProfiler-Script-Nonce', '".$scriptNonce[1]."');", $content);
        $this->assertStringContainsString("xhr.setRequestHeader('X-SymfonyProfiler-Style-Nonce', '".$styleNonce[1]."');", $content);
        $this->assertStringContainsString("script.nonce = '".$scriptNonce[1]."';", $content);
    }

    public function testToolbarActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->toolbarAction(Request::create('/_wdt/foo-token'), null);
    }

    #[DataProvider('getEmptyTokenCases')]
    public function testToolbarActionWithEmptyToken($token)
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $profiler = $this->createStub(Profiler::class);

        $controller = new ProfilerController($urlGenerator, $profiler, new Environment(new ArrayLoader()), []);

        $response = $controller->toolbarAction(Request::create('/_wdt/empty'), $token);
        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testToolbarHasNoJavascriptUrl()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/');
        $crawler = $client->request('GET', '/_wdt/'.$client->getResponse()->headers->get('X-Debug-Token'));

        $this->assertCount(1, $crawler->filter('a.sf-toolbar-ajax-clear'));
        $this->assertCount(0, $crawler->filter('a[href^="javascript:"]'));
    }

    public function testToolbarStylesheetActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->toolbarStylesheetAction();
    }

    public function testToolbarStylesheetAction()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/_wdt/styles');

        $response = $client->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/css; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('max-age=600, private', $response->headers->get('Cache-Control'));
    }

    public static function getEmptyTokenCases()
    {
        return [
            [null],
            // "empty" is also a valid empty token case, see https://github.com/symfony/symfony/issues/10806
            ['empty'],
        ];
    }

    public function testOpenActionWithProfilerDisabled()
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $twig = $this->createStub(Environment::class);

        $controller = new ProfilerController($urlGenerator, null, $twig, [], null, __DIR__.'/../..');
        $controller->openAction(Request::create('/_profiler/open', Request::METHOD_GET, ['file' => 'README.md']));
    }

    #[DataProvider('getOpenFileCases')]
    public function testOpeningDisallowedPaths($path, $isAllowed)
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $twig = $this->createStub(Environment::class);
        $profiler = $this->createStub(Profiler::class);

        $controller = new ProfilerController($urlGenerator, $profiler, $twig, [], null, __DIR__.'/../..');

        try {
            $response = $controller->openAction(Request::create('/_wdt/open', 'GET', ['file' => $path]));
            $this->assertEquals(200, $response->getStatusCode());
            $this->assertTrue($isAllowed);
        } catch (NotFoundHttpException $e) {
            $this->assertFalse($isAllowed);
        }
    }

    public static function getOpenFileCases()
    {
        return [
            ['README.md', true],
            ['composer.json', true],
            ['Controller/ProfilerController.php', true],
            ['.gitignore', false],
            ['../TwigBundle/README.md', false],
            ['Controller/../README.md', false],
            ['Controller/./ProfilerController.php', false],
            ['', false],
            ['Controller', false],
        ];
    }

    public function testOpeningWithoutFile()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $twig = $this->createStub(Environment::class);
        $profiler = $this->createStub(Profiler::class);

        $controller = new ProfilerController($urlGenerator, $profiler, $twig, [], null, __DIR__.'/../..');

        $this->expectException(NotFoundHttpException::class);

        $controller->openAction(Request::create('/_profiler/open'));
    }

    public function testOpeningPassesTheLineAsAnInteger()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $profiler = $this->createStub(Profiler::class);
        $lines = [];
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $template, array $context) use (&$lines): string {
            $lines[] = $context['line'];

            return '';
        });

        $controller = new ProfilerController($urlGenerator, $profiler, $twig, [], null, __DIR__.'/../..');
        $controller->openAction(Request::create('/_profiler/open', Request::METHOD_GET, ['file' => 'README.md', 'line' => '12']));
        $controller->openAction(Request::create('/_profiler/open', Request::METHOD_GET, ['file' => 'README.md']));

        $this->assertSame([12, 0], $lines);
    }

    #[DataProvider('provideCspVariants')]
    public function testReturns404onTokenNotFound($withCsp)
    {
        $twig = $this->createStub(Environment::class);
        $profiler = $this->createMock(Profiler::class);

        $profiler
            ->expects($this->exactly(2))
            ->method('loadProfile')
            ->willReturnCallback(static fn ($token) => 'found' == $token ? new Profile($token) : null)
        ;

        $controller = $this->createController($profiler, $twig, $withCsp);

        $response = $controller->toolbarAction(Request::create('/_wdt/found'), 'found');
        $this->assertEquals(200, $response->getStatusCode());

        $response = $controller->toolbarAction(Request::create('/_wdt/notFound'), 'notFound');
        $this->assertEquals(404, $response->getStatusCode());
    }

    public function testSearchBarActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->searchBarAction(Request::create('/_profiler/search_bar'));
    }

    public function testSearchBarActionDefaultPage()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $crawler = $client->request('GET', '/_profiler/search_bar');

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        foreach (['ip', 'status_code', 'url', 'token', 'start', 'end'] as $searchCriteria) {
            $this->assertSame('', $crawler->filter(\sprintf('form input[name="%s"]', $searchCriteria))->text());
        }
    }

    #[DataProvider('provideCspVariants')]
    public function testSearchResultsAction($withCsp)
    {
        $twig = $this->createMock(Environment::class);
        $profiler = $this->createMock(Profiler::class);

        $controller = $this->createController($profiler, $twig, $withCsp);

        $tokens = [
            [
                'token' => 'token1',
                'ip' => '127.0.0.1',
                'method' => 'GET',
                'url' => 'http://example.com/',
                'time' => 0,
                'parent' => null,
                'status_code' => 200,
                'virtual_type' => 'request',
            ],
            [
                'token' => 'token2',
                'ip' => '127.0.0.1',
                'method' => 'GET',
                'url' => 'http://example.com/not_found',
                'time' => 0,
                'parent' => null,
                'status_code' => 404,
                'virtual_type' => 'request',
            ],
        ];
        $profiler
            ->expects($this->once())
            ->method('find')
            ->willReturn($tokens);

        $request = Request::create('/_profiler/empty/search/results', 'GET', [
            'limit' => 2,
            'ip' => '127.0.0.1',
            'method' => 'GET',
            'url' => 'http://example.com/',
        ]);

        $twig->expects($this->once())
            ->method('render')
            ->with($this->stringEndsWith('results.html.twig'), $this->equalTo([
                'token' => 'empty',
                'profile' => null,
                'tokens' => $tokens,
                'ip' => '127.0.0.1',
                'method' => 'GET',
                'status_code' => null,
                'url' => 'http://example.com/',
                'start' => null,
                'end' => null,
                'limit' => 2,
                'panel' => null,
                'request' => $request,
                'csp_script_nonce' => $withCsp ? 'dummy_nonce' : null,
                'csp_style_nonce' => $withCsp ? 'dummy_nonce' : null,
                'profile_type' => 'request',
                'has_services' => false,
            ]));

        $response = $controller->searchResultsAction($request, 'empty');
        $this->assertEquals(200, $response->getStatusCode());
    }

    #[DataProvider('provideProfileTypes')]
    public function testSearchResultsLinkToTheOtherProfileType(string $type, string $currentLabel, string $otherLabel)
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $crawler = $client->request('GET', '/_profiler/empty/search/results?limit=10&type='.$type);

        $this->assertSame([$currentLabel], $crawler->filter('nav.tab-navigation > a[aria-current="page"]')->extract(['_text']));
        $this->assertSame([$otherLabel], $crawler->filter('nav.tab-navigation > a:not([aria-current])')->extract(['_text']));
    }

    public static function provideProfileTypes(): iterable
    {
        yield ['request', 'HTTP Requests', 'Console Commands'];
        yield ['command', 'Console Commands', 'HTTP Requests'];
    }

    public function testSearchActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->searchBarAction(Request::create('/_profiler/search'));
    }

    public function testSearchActionWithToken()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/');
        $token = $client->getResponse()->headers->get('x-debug-token');
        $client->request('GET', '/_profiler/search?token='.$token);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertSame('/_profiler/'.$token, $client->getResponse()->getTargetUrl());
    }

    public function testSearchActionWithoutToken()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);
        $client->followRedirects();

        $client->request('GET', '/');
        $token = $client->getResponse()->headers->get('x-debug-token');
        $client->request('GET', '/_profiler/search?ip=&method=GET&status_code=&url=&token=&start=&end=&limit=10');

        $this->assertStringContainsString('results found', $client->getResponse()->getContent());
        $this->assertStringContainsString(\sprintf('<a href="/_profiler/%s">%s</a>', $token, $token), $client->getResponse()->getContent());
    }

    public function testSearchActionFiltersOnMultipleMethods()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);
        $client->followRedirects();

        $tokens = [];
        foreach (['GET', 'POST', 'OPTIONS'] as $method) {
            $client->request($method, '/');
            $tokens[$method] = $client->getResponse()->headers->get('x-debug-token');
        }

        $client->request('GET', '/_profiler/search?method[]=GET&method[]=POST&limit=10');
        $content = $client->getResponse()->getContent();

        $this->assertStringContainsString(\sprintf('<a href="/_profiler/%s">%s</a>', $tokens['GET'], $tokens['GET']), $content);
        $this->assertStringContainsString(\sprintf('<a href="/_profiler/%s">%s</a>', $tokens['POST'], $tokens['POST']), $content);
        $this->assertStringNotContainsString(\sprintf('<a href="/_profiler/%s">%s</a>', $tokens['OPTIONS'], $tokens['OPTIONS']), $content);
    }

    #[DataProvider('provideMultipleMethodsQueries')]
    public function testSearchActionWithMultipleMethods(array $query)
    {
        $profiler = $this->createMock(Profiler::class);
        $profiler->expects($this->once())
            ->method('find')
            ->with(null, null, null, null, null, null, null, $this->callback(self::isGetOrPostFilter(...)))
            ->willReturn([]);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects($this->once())
            ->method('generate')
            ->with('_profiler_search_results', $this->callback(static fn (array $parameters) => 'GET,POST' === $parameters['method']))
            ->willReturn('/_profiler/empty/search/results');

        $controller = new ProfilerController($urlGenerator, $profiler, new Environment(new ArrayLoader()), []);

        $response = $controller->searchAction(Request::create('/_profiler/search', 'GET', $query));

        $this->assertSame(302, $response->getStatusCode());
    }

    public static function provideMultipleMethodsQueries(): iterable
    {
        yield 'array' => [['method' => ['GET', 'POST']]];
        yield 'comma separated' => [['method' => 'GET,POST']];
    }

    #[DataProvider('provideMultipleMethodsQueries')]
    public function testSearchResultsActionWithMultipleMethods(array $query)
    {
        $profiler = $this->createMock(Profiler::class);
        $profiler->expects($this->once())
            ->method('find')
            ->with(null, null, null, null, null, null, null, $this->callback(self::isGetOrPostFilter(...)))
            ->willReturn([]);

        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())
            ->method('render')
            ->with($this->stringEndsWith('results.html.twig'), $this->callback(static fn (array $variables) => 'GET,POST' === $variables['method']))
            ->willReturn('');

        $controller = $this->createController($profiler, $twig, false);

        $response = $controller->searchResultsAction(Request::create('/_profiler/empty/search/results', 'GET', $query), 'empty');

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSearchActionStoresMethodsInSession()
    {
        $profiler = $this->createStub(Profiler::class);
        $profiler->method('find')->willReturn([]);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/_profiler/empty/search/results');

        $controller = new ProfilerController($urlGenerator, $profiler, new Environment(new ArrayLoader()), []);

        $request = Request::create('/_profiler/search', 'GET', ['method' => ['GET', 'POST']]);
        $request->setSession($session = new Session(new MockArraySessionStorage()));

        $controller->searchAction($request);

        $this->assertSame('GET,POST', $session->get('_profiler_search_method'));
    }

    #[DataProvider('provideSearchBarMethods')]
    public function testSearchBarActionMethods(array $query, ?string $sessionMethod, array $expected)
    {
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())
            ->method('render')
            ->with($this->stringEndsWith('search.html.twig'), $this->callback(static fn (array $variables) => $expected === $variables['method']))
            ->willReturn('');

        $controller = $this->createController($this->createStub(Profiler::class), $twig, false);

        $request = Request::create('/_profiler/search_bar', 'GET', $query);
        $request->setSession($session = new Session(new MockArraySessionStorage()));
        if (null !== $sessionMethod) {
            $session->set('_profiler_search_method', $sessionMethod);
        }

        $this->assertSame(200, $controller->searchBarAction($request)->getStatusCode());
    }

    public static function provideSearchBarMethods(): iterable
    {
        yield 'no filter' => [[], null, []];
        yield 'from the query' => [['method' => ['GET', 'POST']], null, ['GET', 'POST']];
        yield 'from the session' => [[], 'GET,POST', ['GET', 'POST']];
        yield 'the query wins over the session' => [['method' => ['PUT']], 'GET,POST', ['PUT']];
        yield 'empty values are ignored' => [['method' => ['', 'GET']], null, ['GET']];
        yield 'nested values are ignored' => [['method' => [['GET'], 'POST']], null, ['POST']];
    }

    public function testServicesAction()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel(false, true));
        $crawler = $client->request('GET', '/_profiler/empty/search/results');
        $crawler = $client->click($crawler->selectLink('Container services')->link());

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertFalse($client->getResponse()->headers->has('X-Debug-Token'));
        $this->assertStringNotContainsString('private-billing-value', $client->getResponse()->getContent());

        $crawler = $client->submit($crawler->selectButton('Search services')->form(['q' => 'APP.PAYMENT']));
        $this->assertSame(['app.billing', 'ArrayObject', 'Private', 'app.payment'], $crawler->filter('tbody td')->each(static fn ($cell) => $cell->text()));
    }

    public function testServicesSearch()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel(false, true));

        $crawler = $client->request('GET', '/_profiler/services?q=ArrayObject');
        $this->assertStringContainsString('app.billing', $crawler->filter('tbody')->text());

        $crawler = $client->request('GET', '/_profiler/services?q=app.checkout');
        $this->assertSame('app.checkout Alias for app.billing Public', $crawler->filter('tbody')->text());

        $crawler = $client->request('GET', '/_profiler/services?q=private-billing-value');
        $this->assertStringContainsString('No services found', $crawler->filter('main')->text());
    }

    public function testServiceDetails()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel(false, true));
        $crawler = $client->request('GET', '/_profiler/services?q=app.payment&visibility=private');
        $crawler = $client->click($crawler->selectLink('app.billing')->link());

        $this->assertSame('app.billing', $crawler->filter('#collector-content h2')->text());
        $this->assertStringContainsString('removed or inlined', $crawler->filter('#collector-content p')->text());
        $this->assertSame('Private', $crawler->filterXPath('//tr[th="Visibility"]/td')->text());
        $this->assertSame('No', $crawler->filterXPath('//tr[th="Shared"]/td')->text());
        $this->assertSame('Yes', $crawler->filterXPath('//tr[th="Autowired"]/td')->text());
        $this->assertStringNotContainsString('private-billing-value', $client->getResponse()->getContent());

        $crawler = $client->click($crawler->selectLink('Back to results')->link());
        $this->assertSame('app.payment', $crawler->filter('#service-search')->attr('value'));
        $this->assertSame('private', $crawler->filter('select[name="visibility"] option[selected]')->attr('value'));
    }

    public function testAliasHasItsOwnVisibility()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel(false, true));
        $crawler = $client->request('GET', '/_profiler/services?q=app.billing');
        $this->assertCount(2, $crawler->filter('tbody tr'));

        $crawler = $client->submit($crawler->selectButton('Search services')->form(['visibility' => 'public']));
        $this->assertSame(['app.checkout'], $crawler->filter('tbody td:first-child')->extract(['_text']));

        $crawler = $client->click($crawler->selectLink('app.checkout')->link());
        $this->assertSame('Public', $crawler->filterXPath('//tr[th="Visibility"]/td')->text());
        $this->assertCount(0, $crawler->filter('#collector-content p.help'));
        $this->assertCount(0, $crawler->filterXPath('//tr[th="Shared"]'));

        $crawler = $client->click($crawler->selectLink('app.billing')->link());
        $this->assertSame('Private', $crawler->filterXPath('//tr[th="Visibility"]/td')->text());
    }

    public function testUnknownServiceReturnsNotFound()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel(false, true));
        $client->request('GET', '/_profiler/services?service=app.missing');
        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testServicePaginationKeepsSearchQuery()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel(false, true));
        $crawler = $client->request('GET', '/_profiler/services?q=Symfony&visibility=private');
        $this->assertCount(100, $crawler->filter('tbody tr'));
        $firstPage = $crawler->filter('tbody td:first-child')->extract(['_text']);

        $crawler = $client->click($crawler->selectLink('Next')->link());
        $this->assertSame('Symfony', $crawler->filter('#service-search')->attr('value'));
        $this->assertSame('private', $crawler->filter('select[name="visibility"] option[selected]')->attr('value'));
        $this->assertCount(1, $crawler->selectLink('Previous'));
        $secondPage = $crawler->filter('tbody td:first-child')->extract(['_text']);
        $this->assertSame([], array_intersect($firstPage, $secondPage));

        $crawler = $client->click($crawler->filter('tbody td:first-child a')->first()->link());
        $crawler = $client->click($crawler->selectLink('Back to results')->link());
        $this->assertSame($secondPage, $crawler->filter('tbody td:first-child')->extract(['_text']));
    }

    public function testServicesWithoutDebugContainer()
    {
        $client = new KernelBrowser(new WebProfilerBundleKernel());
        $crawler = $client->request('GET', '/_profiler/empty/search/results');
        $this->assertCount(0, $crawler->selectLink('Container services'));

        $client->request('GET', '/_profiler/services');
        $this->assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testPhpinfoActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->phpinfoAction();
    }

    public function testPhpinfoAction()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/_profiler/phpinfo');

        $this->assertStringContainsString('PHP Credits', $client->getResponse()->getContent());
        $this->assertSame('text/plain; charset=UTF-8', $client->getResponse()->headers->get('Content-Type'));
    }

    public function testFontActionWithProfilerDisabled()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $controller = new ProfilerController($urlGenerator, null, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The profiler must be enabled.');

        $controller->fontAction('JetBrainsMono');
    }

    public function testFontActionWithInvalidFontName()
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $profiler = $this->createStub(Profiler::class);

        $controller = new ProfilerController($urlGenerator, $profiler, new Environment(new ArrayLoader()), []);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Font file "InvalidFontName.woff2" not found.');

        $controller->fontAction('InvalidFontName');
    }

    public function testDownloadFontAction()
    {
        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);

        $client->request('GET', '/_profiler/font/JetBrainsMono.woff2');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('font/woff2', $client->getResponse()->headers->get('content-type'));
    }

    public static function provideCspVariants(): array
    {
        return [
            [true],
            [false],
        ];
    }

    #[DataProvider('defaultPanelProvider')]
    public function testDefaultPanel(string $expectedPanel, Profile $profile)
    {
        $this->assertDefaultPanel($expectedPanel, $profile);
    }

    public static function defaultPanelProvider(): \Generator
    {
        // Test default behavior
        $profile = new Profile('xxxxxx');
        $profile->addCollector($requestDataCollector = new RequestDataCollector());
        yield [$requestDataCollector->getName(), $profile];

        // Test exception
        $profile = new Profile('xxxxxx');
        $profile->addCollector($exceptionDataCollector = new ExceptionDataCollector());
        $exceptionDataCollector->collect(new Request(), new Response(), new \DomainException());
        yield [$exceptionDataCollector->getName(), $profile];
    }

    private function createController($profiler, $twig, $withCSP, array $templates = []): ProfilerController
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        if ($withCSP) {
            $nonceGenerator = $this->createStub(NonceGenerator::class);
            $nonceGenerator->method('generate')->willReturn('dummy_nonce');

            return new ProfilerController($urlGenerator, $profiler, $twig, $templates, new ContentSecurityPolicyHandler($nonceGenerator));
        }

        return new ProfilerController($urlGenerator, $profiler, $twig, $templates);
    }

    public function testDumpPanelExceptionPriority()
    {
        $exceptionDataCollector = new ExceptionDataCollector();
        $exceptionDataCollector->collect(new Request(), new Response(), new \DomainException());

        $dumpDataCollector = $this->createDumpDataCollector();

        $profile = new Profile('xxxxxx');
        $profile->setCollectors([$exceptionDataCollector, $dumpDataCollector]);

        $this->assertDefaultPanel($exceptionDataCollector->getName(), $profile);
    }

    public function testDumpPanelWhenDefinedAfterwards()
    {
        $exceptionDataCollector = new ExceptionDataCollector();
        $exceptionDataCollector->collect(new Request(), new Response(), new \DomainException());

        $dumpDataCollector = $this->createDumpDataCollector();
        $dumpDataCollector
            ->expects($this->atLeastOnce())
            ->method('getDumpsCount')
            ->willReturn(1)
        ;

        $profile = new Profile('xxxxxx');
        $profile->setCollectors([$dumpDataCollector, $exceptionDataCollector]);

        $this->assertDefaultPanel($exceptionDataCollector->getName(), $profile);
    }

    public function testDumpPanel()
    {
        $dumpDataCollector = $this->createDumpDataCollector();
        $dumpDataCollector
            ->expects($this->atLeastOnce())
            ->method('getDumpsCount')
            ->willReturn(1)
        ;

        $profile = new Profile('xxxxxx');
        $profile->addCollector($dumpDataCollector);

        $this->assertDefaultPanel($dumpDataCollector->getName(), $profile);
    }

    private function createDumpDataCollector(): MockObject&DumpDataCollector
    {
        $dumpDataCollector = $this->createMock(DumpDataCollector::class);
        $dumpDataCollector
            ->expects($this->atLeastOnce())
            ->method('getName')
            ->willReturn('dump');

        return $dumpDataCollector;
    }

    private function assertDefaultPanel(string $expectedPanel, Profile $profile)
    {
        $profiler = $this->createMock(Profiler::class);
        $profiler
            ->expects($this->atLeastOnce())
            ->method('loadProfile')
            ->with($profile->getToken())
            ->willReturn($profile);

        $collectorsNames = array_keys($profile->getCollectors());

        $profiler
            ->expects($this->atLeastOnce())
            ->method('has')
            ->with($this->logicalXor(...$collectorsNames))
            ->willReturn(true);

        $expectedTemplate = 'expected_template.html.twig';

        $loader = $this->createMock(LoaderInterface::class);
        $loader
            ->expects($this->atLeastOnce())
            ->method('exists')
            ->with($this->logicalXor($expectedTemplate, 'other_template.html.twig'))
            ->willReturn(true);

        $twig = $this->createMock(Environment::class);
        $twig
            ->expects($this->atLeastOnce())
            ->method('getLoader')
            ->willReturn($loader);
        $twig
            ->expects($this->once())
            ->method('render')
            ->with($expectedTemplate);

        $this
            ->createController($profiler, $twig, false, \array_map(static function (string $collectorName) use ($expectedPanel, $expectedTemplate): array {
                if ($collectorName === $expectedPanel) {
                    return [$expectedPanel, $expectedTemplate];
                }

                return [$collectorName, 'other_template.html.twig'];
            }, $collectorsNames))
            ->panelAction(new Request(), $profile->getToken());
    }

    private static function isGetOrPostFilter(\Closure $filter): bool
    {
        return $filter(['virtual_type' => 'request', 'method' => 'GET'])
            && $filter(['virtual_type' => 'request', 'method' => 'POST'])
            && !$filter(['virtual_type' => 'request', 'method' => 'OPTIONS'])
            && !$filter(['virtual_type' => 'command', 'method' => 'GET']);
    }
}
