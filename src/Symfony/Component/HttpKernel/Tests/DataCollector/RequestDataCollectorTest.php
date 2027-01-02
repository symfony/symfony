<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\DataCollector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\DataCollector\RequestDataCollector;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\HttpKernel\Profiler\ProfilerStorageInterface;
use Symfony\Component\HttpKernel\Tests\Fixtures\DataCollector\ChildController;
use Symfony\Component\HttpKernel\Tests\Fixtures\DataCollector\DummyController;
use Symfony\Component\HttpKernel\Tests\Fixtures\DataCollector\ParentController;

class RequestDataCollectorTest extends TestCase
{
    public function testCollect()
    {
        $c = new RequestDataCollector();

        $c->collect($request = $this->createRequest(), $this->createResponse());
        $c->lateCollect();

        $attributes = $c->getRequestAttributes();

        $this->assertSame('request', $c->getName());
        $this->assertInstanceOf(ParameterBag::class, $c->getRequestHeaders());
        $this->assertInstanceOf(ParameterBag::class, $c->getRequestServer());
        $this->assertInstanceOf(ParameterBag::class, $c->getRequestCookies());
        $this->assertInstanceOf(ParameterBag::class, $attributes);
        $this->assertInstanceOf(ParameterBag::class, $c->getRequestRequest());
        $this->assertInstanceOf(ParameterBag::class, $c->getRequestQuery());
        $this->assertInstanceOf(ParameterBag::class, $c->getResponseCookies());
        $this->assertSame('html', $c->getFormat());
        $this->assertEquals('foobar', $c->getRoute());
        $this->assertEquals(['name' => 'foo'], $c->getRouteParams());
        $this->assertSame([], $c->getSessionAttributes());
        $this->assertSame('en', $c->getLocale());
        $this->assertContainsEquals(__FILE__, $attributes->get('resource'));
        $this->assertSame('stdClass', $attributes->get('object')->getType());

        $this->assertInstanceOf(ParameterBag::class, $c->getResponseHeaders());
        $this->assertSame('OK', $c->getStatusText());
        $this->assertSame(200, $c->getStatusCode());
        $this->assertSame('application/json', $c->getContentType());
    }

    public function testCollectWithoutRouteParams()
    {
        $request = $this->createRequest([]);

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $this->assertEquals([], $c->getRouteParams());
    }

    #[DataProvider('provideControllerCallables')]
    public function testControllerInspection($name, $callable, $expected)
    {
        $c = new RequestDataCollector();
        $request = $this->createRequest();
        $response = $this->createResponse();
        $this->injectController($c, $callable, $request);
        $c->collect($request, $response);
        $c->lateCollect();

        $this->assertSame($expected, $c->getController()->getValue(true), \sprintf('Testing: %s', $name));
    }

    public static function provideControllerCallables(): array
    {
        // make sure we always match the line number
        $controller = new DummyController();

        $r1 = new \ReflectionMethod($controller, 'regularCallable');
        $r2 = new \ReflectionMethod($controller, 'staticControllerMethod');
        $r3 = new \ReflectionClass($controller);

        $childController = new ChildController();
        $r4 = new \ReflectionClass($childController);
        $r5 = new \ReflectionMethod($childController, 'parentMethod');
        $r6 = new \ReflectionMethod($childController, 'traitMethod');

        // test name, callable, expected
        return [
            [
                '"Regular" callable',
                [$controller, 'regularCallable'],
                [
                    'class' => DummyController::class,
                    'method' => 'regularCallable',
                    'file' => $r1->getFileName(),
                    'line' => $r1->getStartLine(),
                ],
            ],

            [
                'Closure',
                static fn () => 'foo',
                [
                    'class' => \sprintf('{closure:%s():%d}', __METHOD__, __LINE__ - 2),
                    'method' => null,
                    'file' => __FILE__,
                    'line' => __LINE__ - 5,
                ],
            ],

            [
                'First-class callable closure',
                $controller->regularCallable(...),
                [
                    'class' => DummyController::class,
                    'method' => 'regularCallable',
                    'file' => $r1->getFileName(),
                    'line' => $r1->getStartLine(),
                ],
            ],

            [
                'Static callback as string',
                DummyController::class.'::staticControllerMethod',
                [
                    'class' => DummyController::class,
                    'method' => 'staticControllerMethod',
                    'file' => $r2->getFileName(),
                    'line' => $r2->getStartLine(),
                ],
            ],

            [
                'Static callable with instance',
                [$controller, 'staticControllerMethod'],
                [
                    'class' => DummyController::class,
                    'method' => 'staticControllerMethod',
                    'file' => $r2->getFileName(),
                    'line' => $r2->getStartLine(),
                ],
            ],

            [
                'Static callable with class name',
                [DummyController::class, 'staticControllerMethod'],
                [
                    'class' => DummyController::class,
                    'method' => 'staticControllerMethod',
                    'file' => $r2->getFileName(),
                    'line' => $r2->getStartLine(),
                ],
            ],

            [
                'Callable with method defined in a parent class',
                [$childController, 'regularCallable'],
                [
                    'class' => ChildController::class,
                    'method' => 'regularCallable',
                    'file' => $r1->getFileName(),
                    'line' => $r1->getStartLine(),
                    'method_class' => DummyController::class,
                    'class_file' => $r4->getFileName(),
                    'class_line' => $r4->getStartLine(),
                ],
            ],

            [
                'Callable with method defined in a parent class of the same file',
                [$childController, 'parentMethod'],
                [
                    'class' => ChildController::class,
                    'method' => 'parentMethod',
                    'file' => $r4->getFileName(),
                    'line' => $r5->getStartLine(),
                    'method_class' => ParentController::class,
                    'class_file' => $r4->getFileName(),
                    'class_line' => $r4->getStartLine(),
                ],
            ],

            [
                'Callable with method defined in a trait',
                [$childController, 'traitMethod'],
                [
                    'class' => ChildController::class,
                    'method' => 'traitMethod',
                    'file' => $r6->getFileName(),
                    'line' => $r6->getStartLine(),
                    'method_class' => ChildController::class,
                    'class_file' => $r4->getFileName(),
                    'class_line' => $r4->getStartLine(),
                ],
            ],

            [
                'Callable with instance depending on __call()',
                [$controller, 'magicMethod'],
                [
                    'class' => DummyController::class,
                    'method' => 'magicMethod',
                    'file' => 'n/a',
                    'line' => 'n/a',
                ],
            ],

            [
                'Callable with class name depending on __callStatic()',
                [DummyController::class, 'magicMethod'],
                [
                    'class' => DummyController::class,
                    'method' => 'magicMethod',
                    'file' => 'n/a',
                    'line' => 'n/a',
                ],
            ],

            [
                'Invokable controller',
                $controller,
                [
                    'class' => DummyController::class,
                    'method' => null,
                    'file' => $r3->getFileName(),
                    'line' => $r3->getStartLine(),
                ],
            ],
        ];
    }

    public function testItIgnoresInvalidCallables()
    {
        $request = $this->createRequestWithSession();
        $response = new RedirectResponse('/');

        $c = new RequestDataCollector();
        $c->collect($request, $response);

        $this->assertSame('n/a', $c->getController());
    }

    public function testItAddsRedirectedAttributesWhenRequestContainsSpecificCookie()
    {
        $request = $this->createRequest();
        $request->cookies->add([
            'sf_redirect' => '{}',
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);

        $c = new RequestDataCollector();
        $c->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $this->createResponse()));

        $this->assertTrue($request->attributes->get('_redirected'));
    }

    public function testItSetsARedirectCookieIfTheResponseIsARedirection()
    {
        $c = new RequestDataCollector();

        $response = $this->createResponse();
        $response->setStatusCode(302);
        $response->headers->set('Location', '/somewhere-else');

        $c->collect($request = $this->createRequest(), $response);
        $c->lateCollect();

        $cookie = $this->getCookieByName($response, 'sf_redirect');

        $this->assertNotEmpty($cookie->getValue());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertFalse($cookie->isSecure());
    }

    public function testItCollectsTheRedirectionAndClearTheCookie()
    {
        $c = new RequestDataCollector();

        $request = $this->createRequest();
        $request->attributes->set('_redirected', true);
        $request->cookies->add([
            'sf_redirect' => '{"method": "POST"}',
        ]);

        $c->collect($request, $response = $this->createResponse());
        $c->lateCollect();

        $this->assertEquals('POST', $c->getRedirect()['method']);

        $cookie = $this->getCookieByName($response, 'sf_redirect');
        $this->assertNull($cookie->getValue());
    }

    public function testItCollectsTheSessionTraceProperly()
    {
        $collector = new RequestDataCollector();
        $request = $this->createRequest();

        // RequestDataCollectorTest doesn't implement SessionInterface or SessionBagInterface, therefore should do nothing.
        $collector->collectSessionUsage();

        $collector->collect($request, $this->createResponse());
        $this->assertSame([], $collector->getSessionUsages());

        $collector->reset();

        $session = $this->createStub(SessionInterface::class);
        $session->method('getMetadataBag')->willReturnCallback(static function () use ($collector) {
            $collector->collectSessionUsage();

            return new MetadataBag();
        });
        $session->getMetadataBag();

        $collector->collect($request, $this->createResponse());
        $collector->lateCollect();

        $usages = $collector->getSessionUsages();

        $this->assertCount(1, $usages);
        $this->assertSame(__FILE__, $usages[0]['file']);
        $this->assertSame(__LINE__ - 9, $line = $usages[0]['line']);

        $trace = $usages[0]['trace'];
        $this->assertSame('getMetadataBag', $trace[0]['function']);
        $this->assertSame(self::class, $class = $trace[1]['class']);

        $this->assertSame(\sprintf('%s:%s', $class, $line), $usages[0]['name']);
    }

    public function testItCollectsTheSessionSavedBeforeTheProfiler()
    {
        $collector = new RequestDataCollector();
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $profiler->add($collector);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($collector);
        $dispatcher->addSubscriber(new SessionListener());
        $dispatcher->addSubscriber(new ProfilerListener($profiler, new RequestStack()));
        $dispatcher->addListener(KernelEvents::RESPONSE, static fn (ResponseEvent $event) => $event->getRequest()->getSession()->getFlashBag()->add('notice', 'baz'), -998);

        $request = $this->createRequestWithSession();
        $request->getSession()->set('foo', 'bar');

        $dispatcher->dispatch(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $this->createResponse()), KernelEvents::RESPONSE);
        $collector->lateCollect();

        $this->assertFalse($request->getSession()->isStarted());
        $this->assertSame('bar', $collector->getSessionAttributes()['foo']->getValue());
        $this->assertSame(['baz'], $collector->getFlashes()['notice']->getValue(true));
        $this->assertArrayHasKey('Created', $collector->getSessionMetadata());
    }

    public function testItDoesNotCreateTheSessionOfARequestThatDoesNotUseIt()
    {
        $collector = new RequestDataCollector();
        $request = $this->createRequest();
        $request->setSessionFactory(static fn () => new Session(new MockArraySessionStorage()));

        $collector->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $this->createResponse()));

        $this->assertFalse($request->hasSession(true));
    }

    public function testItDoesNotReportItsOwnSessionReadsAsUsages()
    {
        $collector = new RequestDataCollector();
        $request = $this->createRequest();
        $request->setSession(new Session(new MockArraySessionStorage(), null, null, $collector->collectSessionUsage(...)));
        $request->getSession()->start();
        $collector->reset();

        $collector->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $this->createResponse()));
        $collector->collect($request, $this->createResponse());
        $collector->lateCollect();

        $this->assertCount(0, $collector->getSessionUsages());
    }

    public function testStatelessCheck()
    {
        $requestStack = new RequestStack();
        $request = $this->createRequest();
        $requestStack->push($request);

        $collector = new RequestDataCollector($requestStack);
        $collector->collect($request, $response = $this->createResponse());
        $collector->lateCollect();

        $this->assertFalse($collector->getStatelessCheck());

        $requestStack = new RequestStack();
        $request = $this->createRequest();
        $request->attributes->set('_stateless', true);
        $requestStack->push($request);

        $collector = new RequestDataCollector($requestStack);
        $collector->collect($request, $response = $this->createResponse());
        $collector->lateCollect();

        $this->assertTrue($collector->getStatelessCheck());

        $requestStack = new RequestStack();
        $request = $this->createRequest();

        $collector = new RequestDataCollector($requestStack);
        $collector->collect($request, $response = $this->createResponse());
        $collector->lateCollect();

        $this->assertFalse($collector->getStatelessCheck());
    }

    public function testItHidesPassword()
    {
        $c = new RequestDataCollector();

        $request = Request::create(
            'http://test.com/login',
            'POST',
            ['_password' => ' _password@123'],
            [],
            [],
            [],
            '_password=%20_password%40123'
        );

        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $this->assertEquals('******', $c->getRequestRequest()->get('_password'));
        $this->assertEquals('_password=******', $c->getContent());
    }

    protected function createRequest($routeParams = ['name' => 'foo'])
    {
        $request = Request::create('http://test.com/foo?bar=baz');
        $request->attributes->set('foo', 'bar');
        $request->attributes->set('_route', 'foobar');
        $request->attributes->set('_route_params', $routeParams);
        $request->attributes->set('resource', fopen(__FILE__, 'r'));
        $request->attributes->set('object', new \stdClass());

        return $request;
    }

    private function createRequestWithSession()
    {
        $request = $this->createRequest();
        $request->attributes->set('_controller', 'Foo::bar');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->getSession()->start();

        return $request;
    }

    protected function createResponse()
    {
        $response = new Response();
        $response->setStatusCode(200);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('X-Foo-Bar', null);
        $response->headers->setCookie(new Cookie('foo', 'bar', 1, '/foo', 'localhost', true, true, false, null));
        $response->headers->setCookie(new Cookie('bar', 'foo', \DateTimeImmutable::createFromTimestamp(946684800), '/', null, false, true, false, null));
        $response->headers->setCookie(new Cookie('bazz', 'foo', '2000-12-12', '/', null, false, true, false, null));

        return $response;
    }

    /**
     * Inject the given controller callable into the data collector.
     */
    protected function injectController($collector, $controller, $request)
    {
        $resolver = $this->createStub(ControllerResolverInterface::class);
        $httpKernel = new HttpKernel(new EventDispatcher(), $resolver, null, $this->createStub(ArgumentResolverInterface::class));
        $event = new ControllerEvent($httpKernel, $controller, $request, HttpKernelInterface::MAIN_REQUEST);
        $collector->onKernelController($event);
    }

    private function getCookieByName(Response $response, $name)
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() == $name) {
                return $cookie;
            }
        }

        throw new \InvalidArgumentException(\sprintf('Cookie named "%s" is not in response', $name));
    }

    #[DataProvider('provideJsonContentTypes')]
    public function testIsJson($contentType, $expected)
    {
        $response = $this->createResponse();
        $request = $this->createRequest();
        $request->headers->set('Content-Type', $contentType);

        $c = new RequestDataCollector();
        $c->collect($request, $response);

        $this->assertSame($expected, $c->isJsonRequest());
    }

    public static function provideJsonContentTypes(): array
    {
        return [
            ['text/csv', false],
            ['application/json', true],
            ['application/JSON', true],
            ['application/hal+json', true],
            ['application/xml+json', true],
            ['application/json; charset=utf-8', true],
            ['application/problem+json;charset=UTF-8', true],
            ['application/vnd.api+json', true],
            ['application/merge-patch+json', true],
            ['application/xml', false],
            ['application/jsonp', false],
            ['application/json-seq', false],
            ['', false],
        ];
    }

    public function testIsJsonWithoutContentType()
    {
        $request = Request::create('/', 'POST', [], [], [], [], '{"foo": "bar"}');
        $request->headers->remove('Content-Type');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());

        $this->assertFalse($c->isJsonRequest());

        $c->lateCollect();

        $this->assertFalse($c->isJsonRequest());
    }

    #[DataProvider('providePrettyJson')]
    public function testGetPrettyJsonValidity($content, $expected)
    {
        $response = $this->createResponse();
        $request = Request::create('/', 'POST', [], [], [], [], $content);

        $c = new RequestDataCollector();
        $c->collect($request, $response);

        $this->assertSame($expected, $c->getPrettyJson());
    }

    public static function providePrettyJson(): array
    {
        return [
            ['null', 'null'],
            ['{ "foo": "bar" }', '{
    "foo": "bar"
}'],
            ['{ "abc" }', null],
            ['', null],
        ];
    }

    public function testCurlCommandGet()
    {
        $request = Request::create('http://test.com/foo?bar=baz');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringStartsWith("curl \\\n  --compressed", $curlCommand);
        $this->assertStringContainsString("--url 'http://test.com/foo?bar=baz'", $curlCommand);
        $this->assertStringNotContainsString('--request', $curlCommand);
    }

    public function testCurlCommandPost()
    {
        $request = Request::create('http://test.com/foo', 'POST', [], [], [], [], '{"key":"value"}');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringContainsString('--request POST', $curlCommand);
        $this->assertStringContainsString('--data-raw', $curlCommand);
        $this->assertStringContainsString('\'{"key":"value"}\'', $curlCommand);
    }

    public function testCurlCommandHead()
    {
        $request = Request::create('http://test.com/foo', 'HEAD');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringContainsString('--head', $curlCommand);
        $this->assertStringNotContainsString('--request', $curlCommand);
    }

    public function testCurlCommandWithHeaders()
    {
        $request = Request::create('http://test.com/foo');
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Custom-Header', 'custom-value');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringContainsString("--header 'Accept: application/json'", $curlCommand);
        $this->assertStringContainsString("--header 'X-Custom-Header: custom-value'", $curlCommand);
        $this->assertStringNotContainsString('Host:', $curlCommand);
    }

    public function testCurlCommandWithCookies()
    {
        $request = Request::create('http://test.com/foo', 'GET', [], ['session' => 'abc123', 'lang' => 'en', 'note' => 'hello world', 'prefs' => ['setting1' => 'value1', 'setting2' => 'value2', 'setting3' => ['listItem1', 'listItem2']]]);

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringContainsString('--cookie', $curlCommand);
        $this->assertStringContainsString('session=abc123', $curlCommand);
        $this->assertStringContainsString('lang=en', $curlCommand);
        $this->assertStringContainsString('prefs[setting1]=value1', $curlCommand);
        $this->assertStringContainsString('prefs[setting2]=value2', $curlCommand);
        $this->assertStringContainsString('prefs[setting3][0]=listItem1', $curlCommand);
        $this->assertStringContainsString('prefs[setting3][1]=listItem2', $curlCommand);
        // a cookie is not form data, so a space is "%20" and "+" stays a literal plus
        $this->assertStringContainsString('note=hello%20world', $curlCommand);
    }

    public function testCurlCommandEscapesArgumentsForAPosixShell()
    {
        $request = Request::create('http://test.com/foo', 'POST', [], [], [], [], "it's `id` \$(id) & echo");
        $request->headers->set('X-Shell', 'a`id`b $(id) & echo');
        $request->headers->set('X-Binary', "a\xffb");

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringContainsString("--header 'X-Shell: a`id`b \$(id) & echo'", $curlCommand);
        $this->assertStringContainsString("--header 'X-Binary: a\xffb'", $curlCommand);
        $this->assertStringContainsString("--data-raw 'it'\\''s `id` \$(id) & echo'", $curlCommand);
    }

    public function testCurlCommandWithCookieHoldingAnEmptyArray()
    {
        $request = Request::create('http://test.com/foo', 'GET', [], ['prefs' => []]);

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $this->assertStringNotContainsString('--cookie', $c->getCurlCommand());
    }

    public function testCurlCommandPutWithBody()
    {
        $request = Request::create('http://test.com/resource/1', 'PUT', [], [], [], [], 'updated data');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringContainsString('--request PUT', $curlCommand);
        $this->assertStringContainsString('--data-raw', $curlCommand);
    }

    public function testCurlCommandDoesNotDuplicateQueryString()
    {
        $request = Request::create('http://test.com/path?foo=bar&baz=qux');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertSame(1, substr_count($curlCommand, 'foo=bar'));
        $this->assertSame(1, substr_count($curlCommand, 'baz=qux'));
    }

    public function testCurlCommandGetWithNoBody()
    {
        $request = Request::create('http://test.com/foo', 'GET');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $curlCommand = $c->getCurlCommand();
        $this->assertStringNotContainsString('--data-raw', $curlCommand);
    }

    public function testCurlCommandHidesPassword()
    {
        $request = Request::create('http://test.com/login', 'POST', ['_password' => ' _password@123'], [], [], [], '_password=%20_password%40123');

        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $c->lateCollect();

        $this->assertStringContainsString("--data-raw '_password=******'", $c->getCurlCommand());
    }

    public function testCurlCommandIsComputedForTheRequestOfEachProfile()
    {
        $c = new RequestDataCollector();
        $c->collect(Request::create('http://test.com/sub'), $this->createResponse());
        $subRequestCollector = clone $c;
        $c->collect(Request::create('http://test.com/main'), $this->createResponse());

        $subRequestCollector->lateCollect();
        $c->lateCollect();

        $this->assertStringContainsString("--url 'http://test.com/sub'", $subRequestCollector->getCurlCommand());
        $this->assertStringContainsString("--url 'http://test.com/main'", $c->getCurlCommand());
    }

    public function testCurlCommandDoesNotDuplicateStoredBody()
    {
        $body = 'unique-request-body';
        $request = Request::create('http://test.com/', 'POST', [], [], [], [], $body);
        $c = new RequestDataCollector();
        $c->collect($request, $this->createResponse());
        $this->assertSame('', $c->getCurlCommand());
        $c->lateCollect();

        $serialized = serialize($c);
        $this->assertSame(1, substr_count($serialized, $body));

        $restored = unserialize($serialized);
        $this->assertSame($body, $restored->getContent());
        $this->assertSame($c->getCurlCommand(), $restored->getCurlCommand());
        $this->assertStringEndsWith("--data-raw 'unique-request-body'", $restored->getCurlCommand());
        $this->assertSame($serialized, serialize($c));
        $this->assertSame($serialized, serialize($restored));
    }

    public function testCurlCommandFromExistingProfile()
    {
        $command = "curl --request POST --data-raw 'existing-body'";
        $c = new RequestDataCollector();
        $c->__unserialize(['data' => ['method' => 'POST', 'content' => 'existing-body', 'curlCommand' => $command]]);

        $this->assertSame($command, $c->getCurlCommand());
    }

    #[DataProvider('provideCurlCommandBodies')]
    public function testCurlCommandBodyAfterSerialization(string $method, string $body, bool $hasBody)
    {
        $c = new RequestDataCollector();
        $c->collect(Request::create('http://test.com/', $method, [], [], [], [], $body), $this->createResponse());
        $c->lateCollect();
        $command = $c->getCurlCommand();
        $c = unserialize(serialize($c));

        $this->assertSame($command, $c->getCurlCommand());
        $this->assertSame($hasBody, str_contains($command, '--data-raw'));
    }

    public static function provideCurlCommandBodies(): iterable
    {
        foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            foreach (['', '0', "a'b\ntext"] as $body) {
                yield [$method, $body, (bool) $body && !\in_array($method, ['GET', 'HEAD'], true)];
            }
        }
    }

    public function testCurlCommandIsEmptyStringWhenNotCollected()
    {
        $c = new RequestDataCollector();
        $this->assertSame('', $c->getCurlCommand());
    }
}
