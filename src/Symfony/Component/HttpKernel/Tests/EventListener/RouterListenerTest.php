<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\EventListener\ValidateRequestListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Controller\RedirectController;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\NoConfigurationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;

class RouterListenerTest extends TestCase
{
    #[DataProvider('getPortData')]
    public function testPort($defaultHttpPort, $defaultHttpsPort, $uri, $expectedHttpPort, $expectedHttpsPort)
    {
        $urlMatcher = $this->createStub(UrlMatcherInterface::class);

        $context = new RequestContext();
        $context->setHttpPort($defaultHttpPort);
        $context->setHttpsPort($defaultHttpsPort);
        $urlMatcher
            ->method('getContext')
            ->willReturn($context);

        $listener = new RouterListener($urlMatcher, new RequestStack());
        $event = $this->createRequestEventForUri($uri);
        $listener->onKernelRequest($event);

        $this->assertEquals($expectedHttpPort, $context->getHttpPort());
        $this->assertEquals($expectedHttpsPort, $context->getHttpsPort());
        $this->assertEquals(str_starts_with($uri, 'https') ? 'https' : 'http', $context->getScheme());
    }

    public static function getPortData()
    {
        return [
            [80, 443, 'http://localhost/', 80, 443],
            [80, 443, 'http://localhost:90/', 90, 443],
            [80, 443, 'https://localhost/', 80, 443],
            [80, 443, 'https://localhost:90/', 80, 90],
        ];
    }

    public function testSchemeRedirectIsPerformedBeforeOtherListenersRun()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/foo?bar=baz');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $urlMatcher = $this->createStub(UrlMatcherInterface::class);
        $urlMatcher->method('match')->willReturn([
            '_controller' => RedirectController::class.'::urlRedirectAction',
            'path' => '/foo',
            'permanent' => true,
            'scheme' => 'https',
            'httpPort' => 80,
            'httpsPort' => 443,
            '_route' => 'foo',
            '_scheme_redirect' => true,
        ]);

        $listener = new RouterListener($urlMatcher, new RequestStack(), new RequestContext());
        $listener->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://localhost/foo?bar=baz', $response->getTargetUrl());

        // nothing downstream, the firewall included, may act on a request that is not served here
        $this->assertFalse($request->attributes->has('_route'));
        $this->assertFalse($request->attributes->has('_controller'));
        $this->assertTrue($event->isPropagationStopped());
    }

    public function testSchemeRedirectIsLeftAloneWhenTheMatcherBuildsItsOwnPayload()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/foo');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $urlMatcher = $this->createStub(UrlMatcherInterface::class);
        $urlMatcher->method('match')->willReturn([
            '_scheme_redirect' => true,
            '_controller' => 'app.custom_redirect_controller',
            '_route' => 'foo',
        ]);

        $listener = new RouterListener($urlMatcher, new RequestStack(), new RequestContext());
        $listener->onKernelRequest($event);

        $this->assertNull($event->getResponse());
        $this->assertSame('app.custom_redirect_controller', $request->attributes->get('_controller'));
    }

    public function testSlashRedirectStillGoesThroughTheController()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/foo');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $urlMatcher = $this->createStub(UrlMatcherInterface::class);
        $urlMatcher->method('match')->willReturn([
            '_controller' => RedirectController::class.'::urlRedirectAction',
            'path' => '/foo/',
            'permanent' => true,
            'scheme' => null,
            'httpPort' => 80,
            'httpsPort' => 443,
            '_route' => 'foo',
        ]);

        $listener = new RouterListener($urlMatcher, new RequestStack(), new RequestContext());
        $listener->onKernelRequest($event);

        $this->assertNull($event->getResponse());
        $this->assertSame('foo', $request->attributes->get('_route'));
    }

    private function createRequestEventForUri(string $uri): RequestEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create($uri);
        $request->attributes->set('_controller', null); // Prevents going in to routing process

        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testRequestMatcher()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $requestMatcher = $this->createMock(RequestMatcherInterface::class);
        $requestMatcher->expects($this->once())
                       ->method('matchRequest')
                       ->with($this->isInstanceOf(Request::class))
                       ->willReturn([]);

        $listener = new RouterListener($requestMatcher, new RequestStack(), new RequestContext());
        $listener->onKernelRequest($event);
    }

    public function testSubRequestWithDifferentMethod()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/', 'post');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $requestMatcher = $this->createStub(RequestMatcherInterface::class);
        $requestMatcher
            ->method('matchRequest')
            ->willReturn([]);

        $context = new RequestContext();

        $listener = new RouterListener($requestMatcher, new RequestStack(), new RequestContext());
        $listener->onKernelRequest($event);

        // sub-request with another HTTP method
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/', 'get');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST);

        $listener->onKernelRequest($event);

        $this->assertEquals('GET', $context->getMethod());
    }

    #[DataProvider('getLoggingParameterData')]
    public function testLoggingParameter($parameter, $log, $parameters)
    {
        $requestMatcher = $this->createMock(RequestMatcherInterface::class);
        $requestMatcher->expects($this->once())
            ->method('matchRequest')
            ->willReturn($parameter);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with($this->equalTo($log), $this->equalTo($parameters));

        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/');

        $listener = new RouterListener($requestMatcher, new RequestStack(), new RequestContext(), $logger);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    }

    public static function getLoggingParameterData()
    {
        return [
            [['_route' => 'foo'], 'Matched route "{route}".', ['route' => 'foo', 'route_parameters' => ['_route' => 'foo'], 'request_uri' => 'http://localhost/', 'method' => 'GET']],
            [[], 'Matched route "{route}".', ['route' => 'n/a', 'route_parameters' => [], 'request_uri' => 'http://localhost/', 'method' => 'GET']],
        ];
    }

    #[DataProvider('provideLoggedRequestUris')]
    public function testLoggedRequestUriIsTheUriOfTheRequest(Request $request, array $trustedProxies = [])
    {
        $logger = new class extends AbstractLogger {
            public array $contexts = [];

            public function log($level, $message, array $context = []): void
            {
                $this->contexts[] = $context;
            }
        };

        $requestMatcher = $this->createStub(RequestMatcherInterface::class);
        $requestMatcher->method('matchRequest')->willReturn(['_route' => 'foo']);
        $listener = new RouterListener($requestMatcher, new RequestStack(), new RequestContext(), $logger);

        Request::setTrustedProxies($trustedProxies, Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        try {
            $listener->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

            $this->assertSame($request->getUri(), $logger->contexts[0]['request_uri']);
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public static function provideLoggedRequestUris(): iterable
    {
        yield 'http' => [Request::create('http://localhost/foo')];
        yield 'https' => [Request::create('https://Example.COM/foo')];
        yield 'http on a custom port' => [Request::create('http://localhost:8080/foo')];
        yield 'https on a custom port' => [Request::create('https://localhost:8443/foo')];
        yield 'http on port 443' => [Request::create('http://localhost:443/foo')];
        yield 'https on port 80' => [Request::create('https://localhost:80/foo')];
        yield 'IPv6 host' => [Request::create('http://[::1]:8080/foo')];
        yield 'query string' => [Request::create('http://localhost/foo?b=2&a=1&c')];
        yield 'encoded path' => [Request::create('http://localhost/f%20o%2Fo')];
        yield 'base URL' => [Request::create('http://localhost/app.php/foo', 'GET', [], [], [], ['SCRIPT_FILENAME' => '/var/www/app.php', 'SCRIPT_NAME' => '/app.php', 'PHP_SELF' => '/app.php/foo'])];

        $request = Request::create('http://localhost/foo', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']);
        $request->headers->set('X-Forwarded-Proto', 'https');
        $request->headers->set('X-Forwarded-Host', 'example.com');
        $request->headers->set('X-Forwarded-Port', '8443');
        yield 'trusted proxy' => [$request, ['10.0.0.1']];

        $request = Request::create('http://localhost/foo', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']);
        $request->headers->set('X-Forwarded-Proto', 'https');
        yield 'trusted proxy without forwarded port' => [$request, ['10.0.0.1']];

        $request = Request::create('http://localhost/foo', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.2']);
        $request->headers->set('X-Forwarded-Host', 'example.com');
        yield 'untrusted proxy' => [$request, ['10.0.0.1']];
    }

    public function testWithBadRequest()
    {
        $requestStack = new RequestStack();

        $requestMatcher = $this->createMock(RequestMatcherInterface::class);
        $requestMatcher->expects($this->never())->method('matchRequest');

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ValidateRequestListener());
        $dispatcher->addSubscriber(new RouterListener($requestMatcher, $requestStack, new RequestContext()));
        $dispatcher->addSubscriber(new ErrorListener(static fn () => new Response('Exception handled', 400)));

        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());

        $request = Request::create('http://localhost/');
        $request->headers->set('host', '###');
        $response = $kernel->handle($request);
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testNoRoutingConfigurationResponse()
    {
        $requestStack = new RequestStack();

        $requestMatcher = $this->createMock(RequestMatcherInterface::class);
        $requestMatcher
            ->expects($this->exactly(2))
            ->method('matchRequest')
            ->willThrowException(new NoConfigurationException())
        ;

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener($requestMatcher, $requestStack, new RequestContext()));

        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());

        $request = Request::create('http://localhost/');

        $response = $kernel->handle($request);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('Welcome', $response->getContent());
        $this->assertStringContainsString('<meta name="viewport" content="width=device-width,initial-scale=1" />', $response->getContent());

        $response = $kernel->handle($request);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('Welcome', $response->getContent());
    }

    public function testRoutingContextOfTheParentIsRestoredAfterNestedMainRequest()
    {
        $context = new RequestContext();
        $matcher = $this->createStub(UrlMatcherInterface::class);
        $matcher->method('getContext')->willReturn($context);

        $requestStack = new RequestStack();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener($matcher, $requestStack, $context));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());

        $request = Request::create('http://example.com/');
        $request->attributes->set('_controller', static function () use ($kernel, $context) {
            $nestedRequest = Request::create('https://example.org/');
            $nestedRequest->attributes->set('_controller', static fn () => new Response());
            $kernel->handle($nestedRequest);

            return new Response($context->getScheme().'://'.$context->getHost());
        });

        $this->assertSame('http://example.com', $kernel->handle($request)->getContent());
    }

    public function testParentContextOfAnUnfinishedSubRequestIsNotRestoredForAnotherRequest()
    {
        $context = new RequestContext();
        $requestStack = new RequestStack();
        $listener = new RouterListener($this->createStub(UrlMatcherInterface::class), $requestStack, $context);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = Request::create('http://example.com/');
        $request->attributes->set('_controller', 'foo');
        $requestStack->push($request);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        // the sub-request ends without kernel.finish_request
        $subRequest = Request::create('http://example.com/_fragment');
        $subRequest->attributes->set('_controller', 'foo');
        $requestStack->push($subRequest);
        $listener->onKernelRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
        $requestStack->pop();
        $requestStack->pop();
        $subRequestId = spl_object_id($subRequest);
        unset($request, $subRequest);

        $requests = [];
        do {
            $requests[] = $request = Request::create('http://example.org/');
        } while ($subRequestId !== spl_object_id($request) && \count($requests) < 100);
        $this->assertSame($subRequestId, spl_object_id($request));

        $request->attributes->set('_controller', 'foo');
        $requestStack->push($request);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertSame('example.org', $context->getHost());
    }

    public function testRequestWithBadHost()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $request->headers->set('host', 'bad host %22');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $requestMatcher = $this->createStub(RequestMatcherInterface::class);

        $listener = new RouterListener($requestMatcher, new RequestStack(), new RequestContext());
        try {
            $listener->onKernelRequest($event);
            self::fail(\sprintf('Expected "%s" or "%s" to be thrown.', BadRequestHttpException::class, BadRequestException::class));
        } catch (\Throwable $e) {
            $this->assertTrue($e instanceof BadRequestHttpException || $e instanceof BadRequestException);
        }
    }

    public function testResourceNotFoundException()
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('No route found for "GET https://www.symfony.com/path" (from "https://www.google.com")');

        $context = new RequestContext();

        $urlMatcher = $this->createStub(UrlMatcherInterface::class);

        $urlMatcher
            ->method('getContext')
            ->willReturn($context);

        $urlMatcher
            ->method('match')
            ->willThrowException(new ResourceNotFoundException());

        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://www.symfony.com/path');
        $request->headers->set('referer', 'https://www.google.com');

        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $listener = new RouterListener($urlMatcher, new RequestStack());
        $listener->onKernelRequest($event);
    }

    public function testMethodNotAllowedException()
    {
        $this->expectException(MethodNotAllowedHttpException::class);
        $this->expectExceptionMessage('No route found for "GET https://www.symfony.com/path": Method Not Allowed (Allow: POST)');

        $context = new RequestContext();

        $urlMatcher = $this->createStub(UrlMatcherInterface::class);

        $urlMatcher
            ->method('getContext')
            ->willReturn($context);

        $urlMatcher
            ->method('match')
            ->willThrowException(new MethodNotAllowedException(['POST']));

        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://www.symfony.com/path');

        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $listener = new RouterListener($urlMatcher, new RequestStack());
        $listener->onKernelRequest($event);
    }

    public function testDefaultQueryParametersSeedTheQueryBag()
    {
        $request = $this->dispatchWithMatchedParameters(
            'http://localhost/user',
            ['_route' => 'user', '_query' => ['page' => 1, 'sort' => 'name']],
        );

        $this->assertSame('1', $request->query->get('page'));
        $this->assertSame('name', $request->query->get('sort'));
    }

    public function testDefaultQueryParametersDoNotOverrideTheRequestQueryString()
    {
        $request = $this->dispatchWithMatchedParameters(
            'http://localhost/user?page=2',
            ['_route' => 'user', '_query' => ['page' => 1, 'sort' => 'name']],
        );

        $this->assertSame('2', $request->query->get('page'));
        $this->assertSame('name', $request->query->get('sort'));
    }

    public function testDefaultQueryParametersDoNotConflictWithAQueryParameterNamedQuery()
    {
        $request = $this->dispatchWithMatchedParameters(
            'http://localhost/user?_query[page]=2',
            ['_route' => 'user', '_query' => ['page' => 1, 'sort' => 'name']],
        );

        $this->assertSame(['page' => '2'], $request->query->all('_query'));
        $this->assertSame('1', $request->query->get('page'));
        $this->assertSame('name', $request->query->get('sort'));
    }

    public function testDefaultQueryParametersAreNotExposedAsRouteParams()
    {
        $request = $this->dispatchWithMatchedParameters(
            'http://localhost/user',
            ['_route' => 'user', '_query' => ['page' => 1]],
        );

        $this->assertSame([], $request->attributes->get('_route_params'));
    }

    public function testDefaultQueryParametersMustBeAnArray()
    {
        $this->expectException(InvalidParameterException::class);
        $this->expectExceptionMessage('Default "_query" must be an array of query parameters for route "user".');

        $this->dispatchWithMatchedParameters('http://localhost/user', ['_route' => 'user', '_query' => 'page=1']);
    }

    private function dispatchWithMatchedParameters(string $uri, array $parameters): Request
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create($uri);
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $requestMatcher = $this->createStub(RequestMatcherInterface::class);
        $requestMatcher->method('matchRequest')->willReturn($parameters);

        (new RouterListener($requestMatcher, new RequestStack(), new RequestContext()))->onKernelRequest($event);

        return $request;
    }

    #[DataProvider('provideRouteMapping')]
    public function testRouteMapping(array $expected, array $parameters)
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('http://localhost/');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $requestMatcher = $this->createStub(RequestMatcherInterface::class);
        $requestMatcher
            ->method('matchRequest')
            ->willReturn($parameters);

        $listener = new RouterListener($requestMatcher, new RequestStack(), new RequestContext());
        $listener->onKernelRequest($event);

        $expected['_route_mapping'] = $parameters['_route_mapping'];
        unset($parameters['_route_mapping']);
        $expected['_route_params'] = $parameters;

        $this->assertEquals($expected, $request->attributes->all());
    }

    public static function provideRouteMapping(): iterable
    {
        yield [
            [
                'conference' => 'vienna-2024',
            ],
            [
                'slug' => 'vienna-2024',
                '_route_mapping' => [
                    'slug' => 'conference',
                ],
            ],
        ];

        yield [
            [
                'article' => [
                    'id' => 'abc123',
                    'date' => '2024-04-24',
                    'slug' => 'symfony-rocks',
                ],
            ],
            [
                'id' => 'abc123',
                'date' => '2024-04-24',
                'slug' => 'symfony-rocks',
                '_route_mapping' => [
                    'id' => 'article',
                    'date' => 'article',
                    'slug' => 'article',
                ],
            ],
        ];

        yield [
            [
                'conference' => ['slug' => 'vienna-2024'],
            ],
            [
                'slug' => 'vienna-2024',
                '_route_mapping' => [
                    'slug' => [
                        'conference',
                        'slug',
                    ],
                ],
            ],
        ];

        yield [
            [
                'article' => [
                    'id' => 'abc123',
                    'date' => '2024-04-24',
                    'slug' => 'symfony-rocks',
                ],
            ],
            [
                'id' => 'abc123',
                'date' => '2024-04-24',
                'slug' => 'symfony-rocks',
                '_route_mapping' => [
                    'id' => [
                        'article',
                        'id',
                    ],
                    'date' => [
                        'article',
                        'date',
                    ],
                    'slug' => [
                        'article',
                        'slug',
                    ],
                ],
            ],
        ];
    }
}
