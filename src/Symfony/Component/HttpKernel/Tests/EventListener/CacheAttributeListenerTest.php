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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\SignedUriException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Attribute\IsSignatureValid;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\CacheAttributeListener;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\EventListener\IsSignatureValidAttributeListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Tests\Fixtures\Attribute\Baz;
use Symfony\Component\HttpKernel\Tests\Fixtures\Controller\CacheAttributeController;

#[Group('time-sensitive')]
class CacheAttributeListenerTest extends TestCase
{
    private CacheAttributeListener $listener;
    private Response $response;
    private Cache $cache;
    private Request $request;
    private ResponseEvent $event;
    private string $defaultTimezone;

    protected function setUp(): void
    {
        $this->defaultTimezone = date_default_timezone_get();
        $this->listener = new CacheAttributeListener();
        $this->response = new Response();
        $this->cache = new Cache();
        $this->request = $this->createRequest($this->cache);
        $this->event = $this->createEventMock($this->request, $this->response);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
    }

    public function testWontReassignResponseWhenResponseIsUnsuccessful()
    {
        $response = $this->event->getResponse();

        $this->response->setStatusCode(500);

        $this->listener->onKernelResponse($this->event);

        $this->assertSame($response, $this->event->getResponse());
    }

    #[TestWith([301])]
    #[TestWith([308])]
    public function testCacheAttributeIsAppliedToPermanentRedirect(int $statusCode)
    {
        $request = $this->createRequest(new Cache(public: true, maxage: 3600));
        $response = new Response('', $statusCode);

        $this->listener->onKernelResponse($this->createEventMock($request, $response));

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
    }

    #[TestWith([301])]
    #[TestWith([308])]
    public function testCacheAttributeEventIsAppliedToPermanentRedirect(int $statusCode)
    {
        $request = new Request();
        $request->attributes->set('_controller', #[Cache(public: true, maxage: 3600)] static fn (): Response => new Response('', $statusCode));

        $response = $this->createKernel()->handle($request);

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
    }

    public function testWontReassignResponseWhenNoConfigurationIsPresent()
    {
        $response = $this->event->getResponse();

        $this->request->attributes->remove('_cache');

        $this->listener->onKernelResponse($this->event);

        $this->assertSame($response, $this->event->getResponse());
    }

    public function testResponseIsPublicIfSharedMaxAgeSetAndPublicNotOverridden()
    {
        $request = $this->createRequest(new Cache(smaxage: 1));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('private'));
    }

    public function testResponseIsPublicIfConfigurationIsPublicTrue()
    {
        $request = $this->createRequest(new Cache(public: true));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('private'));
    }

    public function testResponseIsPrivateIfConfigurationIsPublicFalse()
    {
        $request = $this->createRequest(new Cache(public: false));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
    }

    public function testResponseIsPublicIfConfigurationIsPublicTrueNoStoreFalse()
    {
        $request = $this->createRequest(new Cache(public: true, noStore: false));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('no-store'));
    }

    public function testResponseKeepPublicIfConfigurationIsPublicTrueNoStoreTrue()
    {
        $request = $this->createRequest(new Cache(public: true, noStore: true));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('no-store'));
    }

    public function testResponseKeepPrivateNoStoreIfConfigurationIsNoStoreTrue()
    {
        $request = $this->createRequest(new Cache(noStore: true));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('no-store'));
    }

    public function testResponseIsPublicIfSharedMaxAgeSetAndNoStoreIsTrue()
    {
        $request = $this->createRequest(new Cache(smaxage: 1, noStore: true));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('no-store'));
    }

    public function testResponseVary()
    {
        $vary = ['foobar'];
        $request = $this->createRequest(new Cache(vary: $vary));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));
        $this->assertTrue($this->response->hasVary());
        $result = $this->response->getVary();
        $this->assertSame($vary, $result);
    }

    public function testResponseVaryWhenVaryNotSet()
    {
        $request = $this->createRequest(new Cache());
        $vary = ['foobar'];
        $this->response->setVary($vary);

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));
        $this->assertTrue($this->response->hasVary());
        $result = $this->response->getVary();
        $this->assertNotEmpty($result, 'Existing vary headers should not be removed');
        $this->assertSame($vary, $result, 'Vary header should not be changed');
    }

    public function testResponseIsPrivateIfConfigurationIsPublicNotSet()
    {
        $request = $this->createRequest(new Cache());

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
    }

    public function testAttributeConfigurationsAreSetOnResponse()
    {
        $this->assertNull($this->response->getMaxAge());
        $this->assertNull($this->response->getExpires());
        $this->assertFalse($this->response->headers->hasCacheControlDirective('s-maxage'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('max-stale'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('stale-while-revalidate'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('stale-if-error'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('no-store'));

        $this->request->attributes->set('_cache', [new Cache(
            expires: 'tomorrow',
            maxage: '15',
            smaxage: '15',
            maxStale: '5',
            staleWhileRevalidate: '6',
            staleIfError: '7',
            noStore: true,
        )]);

        $this->listener->onKernelResponse($this->event);

        $this->assertSame(15, $this->response->getMaxAge());
        $this->assertSame('15', $this->response->headers->getCacheControlDirective('s-maxage'));
        $this->assertSame('5', $this->response->headers->getCacheControlDirective('max-stale'));
        $this->assertSame('6', $this->response->headers->getCacheControlDirective('stale-while-revalidate'));
        $this->assertSame('7', $this->response->headers->getCacheControlDirective('stale-if-error'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('no-store'));
        $this->assertInstanceOf(\DateTimeInterface::class, $this->response->getExpires());
    }

    public function testCacheMaxAgeSupportsStrtotimeFormat()
    {
        $this->request->attributes->set('_cache', [new Cache(
            maxage: '1 day',
            smaxage: '1 day',
            maxStale: '1 day',
            staleWhileRevalidate: '1 day',
            staleIfError: '1 day',
        )]);

        $this->listener->onKernelResponse($this->event);

        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('s-maxage'));
        $this->assertSame(86400, $this->response->getMaxAge());
        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('max-stale'));
        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('stale-if-error'));
    }

    public function testCacheMaxAgeIgnoresDaylightSavingTime()
    {
        date_default_timezone_set('America/Los_Angeles');
        ClockMock::withClockMock((new \DateTimeImmutable('2025-11-01 12:00:00', new \DateTimeZone('America/Los_Angeles')))->getTimestamp());

        $this->request->attributes->set('_cache', [new Cache(
            maxage: '1 day',
            smaxage: '1 day',
            maxStale: '1 day',
            staleWhileRevalidate: '1 day',
            staleIfError: '1 day',
        )]);

        $this->listener->onKernelResponse($this->event);

        $this->assertSame(86400, $this->response->getMaxAge());
        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('s-maxage'));
        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('max-stale'));
        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('stale-while-revalidate'));
        $this->assertSame('86400', $this->response->headers->getCacheControlDirective('stale-if-error'));
    }

    #[TestWith(['Europe/Paris', '2026-10-25 02:30:00 +02:00', '+30 seconds', 'Sun, 25 Oct 2026 00:30:30 GMT'])]
    #[TestWith(['America/Los_Angeles', '2026-11-01 01:10:00 -08:00', '+30 minutes', 'Sun, 01 Nov 2026 09:40:00 GMT'])]
    #[TestWith(['Europe/Paris', '2026-10-25 02:30:00 +02:00', 'tomorrow', 'Sun, 25 Oct 2026 23:00:00 GMT'])]
    #[TestWith(['Europe/Paris', '2026-10-25 02:30:00 +02:00', '2026-12-01', 'Mon, 30 Nov 2026 23:00:00 GMT'])]
    #[TestWith(['Europe/Paris', '2026-10-25 02:30:00 +02:00', 'Fri, 24 Aug 2029 00:00:00 GMT', 'Fri, 24 Aug 2029 00:00:00 GMT'])]
    public function testExpiresDuringTheRepeatedHourOfADaylightSavingTimeChange(string $timezone, string $now, string $expires, string $expected)
    {
        date_default_timezone_set($timezone);
        ClockMock::withClockMock((new \DateTimeImmutable($now))->getTimestamp());

        $this->request->attributes->set('_cache', [new Cache(expires: $expires)]);

        $this->listener->onKernelResponse($this->event);

        $this->assertSame($expected, $this->response->headers->get('Expires'));
    }

    #[TestWith(['test.getDate()'])]
    #[TestWith(['date'])]
    #[TestWith(['args["test"].getDate()'])]
    #[TestWith(['request.attributes.get("date")'])]
    public function testLastModifiedNotModifiedResponse(string $expression)
    {
        $entity = new TestEntity();

        $request = $this->createRequest(new Cache(lastModified: $expression));
        $request->attributes->set('date', new \DateTimeImmutable('Fri, 23 Aug 2013 00:00:00 GMT'));
        $request->headers->add(['If-Modified-Since' => 'Fri, 23 Aug 2013 00:00:00 GMT']);

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), static fn (TestEntity $test): Response => new Response(), [$entity], $request, null);

        $listener->onKernelControllerArguments($controllerArgumentsEvent);
        $response = $controllerArgumentsEvent->getController()($entity);

        $this->assertSame(304, $response->getStatusCode());
    }

    #[TestWith(['test.getDate()'])]
    #[TestWith(['date'])]
    #[TestWith(['args["test"].getDate()'])]
    #[TestWith(['request.attributes.get("date")'])]
    public function testLastModifiedHeader(string $expression)
    {
        $entity = new TestEntity();

        $request = $this->createRequest(new Cache(lastModified: $expression));
        $request->attributes->set('date', new \DateTimeImmutable('Fri, 23 Aug 2013 00:00:00 GMT'));

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), static fn (TestEntity $test): Response => new Response(), [$entity], $request, null);
        $listener->onKernelControllerArguments($controllerArgumentsEvent);

        $controllerResponse = $controllerArgumentsEvent->getController()($entity);
        $responseEvent = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $controllerResponse);
        $listener->onKernelResponse($responseEvent);

        $response = $responseEvent->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->has('Last-Modified'));
        $this->assertSame('Fri, 23 Aug 2013 00:00:00 GMT', $response->headers->get('Last-Modified'));
    }

    #[TestWith(['test.getId()'])]
    #[TestWith(['id'])]
    #[TestWith(['args["test"].getId()'])]
    #[TestWith(['request.attributes.get("id")'])]
    public function testEtagNotModifiedResponse(string $expression)
    {
        $entity = new TestEntity();

        $request = $this->createRequest(new Cache(etag: $expression));
        $request->attributes->set('id', '12345');
        $request->headers->add(['If-None-Match' => \sprintf('"%s"', hash('sha256', $entity->getId()))]);

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), static fn (TestEntity $test): Response => new Response(), [$entity], $request, null);

        $listener->onKernelControllerArguments($controllerArgumentsEvent);
        $response = $controllerArgumentsEvent->getController()($entity);

        $this->assertSame(304, $response->getStatusCode());
    }

    #[TestWith(['test.getId()'])]
    #[TestWith(['id'])]
    #[TestWith(['args["test"].getId()'])]
    #[TestWith(['request.attributes.get("id")'])]
    public function testEtagHeader(string $expression)
    {
        $entity = new TestEntity();

        $request = $this->createRequest(new Cache(etag: $expression));
        $request->attributes->set('id', '12345');

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), static fn (TestEntity $test): Response => new Response(), [$entity], $request, null);
        $listener->onKernelControllerArguments($controllerArgumentsEvent);

        $controllerResponse = $controllerArgumentsEvent->getController()($entity);
        $responseEvent = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $controllerResponse);
        $listener->onKernelResponse($responseEvent);

        $response = $responseEvent->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->has('Etag'));
        $this->assertStringContainsString(hash('sha256', $entity->getId()), $response->headers->get('Etag'));
    }

    #[DataProvider('provideLastModifiedHeaderAndEtagClosureCases')]
    public function testLastModifiedHeaderAndEtagHeadersClosures(\Closure $lastModifiedClosure, \Closure $etagClosure)
    {
        $entity = new TestEntity();

        $request = $this->createRequest(new Cache(lastModified: $lastModifiedClosure, etag: $etagClosure));
        $request->attributes->set('date', new \DateTimeImmutable('Fri, 23 Aug 2013 00:00:00 GMT'));
        $request->attributes->set('id', '12345');

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), static fn (TestEntity $test): Response => new Response(), [$entity], $request, null);
        $listener->onKernelControllerArguments($controllerArgumentsEvent);

        $controllerResponse = $controllerArgumentsEvent->getController()($entity);
        $responseEvent = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $controllerResponse);
        $listener->onKernelResponse($responseEvent);

        $response = $responseEvent->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->headers->has('Last-Modified'));
        $this->assertSame('Fri, 23 Aug 2013 00:00:00 GMT', $response->headers->get('Last-Modified'));
        $this->assertTrue($response->headers->has('Etag'));
        $this->assertStringContainsString(hash('sha256', $entity->getId()), $response->headers->get('Etag'));
    }

    public static function provideLastModifiedHeaderAndEtagClosureCases(): iterable
    {
        yield 'using arguments' => [
            static fn (array $arguments, Request $request) => $arguments['test']->getDate(),
            static fn (array $arguments, Request $request) => $arguments['test']->getId(),
        ];

        yield 'using request attributes' => [
            static fn (array $arguments, Request $request) => $request->attributes->get('date'),
            static fn (array $arguments, Request $request) => $request->attributes->get('id'),
        ];
    }

    public function testConfigurationDoesNotOverrideAlreadySetResponseHeaders()
    {
        $request = $this->createRequest(new Cache(
            expires: 'Fri, 24 Aug 2013 00:00:00 GMT',
            maxage: '15',
            smaxage: '15',
            vary: ['foobar'],
            lastModified: 'Fri, 24 Aug 2013 00:00:00 GMT',
            etag: '"12345"',
        ));

        $response = new Response();
        $response->setEtag('"54321"');
        $response->setLastModified(new \DateTimeImmutable('Fri, 23 Aug 2014 00:00:00 GMT'));
        $response->setExpires(new \DateTimeImmutable('Fri, 24 Aug 2014 00:00:00 GMT'));
        $response->setSharedMaxAge(30);
        $response->setMaxAge(30);
        $response->setVary(['foobaz']);

        $listener = new CacheAttributeListener();
        $responseEvent = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $listener->onKernelResponse($responseEvent);

        $this->assertSame('"54321"', $response->getEtag());
        $this->assertEquals(new \DateTimeImmutable('Fri, 23 Aug 2014 00:00:00 GMT'), $response->getLastModified());
        $this->assertEquals(new \DateTimeImmutable('Fri, 24 Aug 2014 00:00:00 GMT'), $response->getExpires());
        $this->assertSame('30', $response->headers->getCacheControlDirective('s-maxage'));
        $this->assertSame(30, $response->getMaxAge());
        $this->assertSame(['foobaz', 'foobar'], $response->getVary());
    }

    public function testAttribute()
    {
        $request = new Request();
        $event = new ControllerArgumentsEvent($this->getKernel(), [new CacheAttributeController(), 'foo'], [], $request, null);
        $this->listener->onKernelControllerArguments($event);

        $response = new Response();
        $event = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $this->listener->onKernelResponse($event);

        $this->assertSame(CacheAttributeController::METHOD_SMAXAGE, $response->getMaxAge());

        $request = new Request();
        $event = new ControllerArgumentsEvent($this->getKernel(), [new CacheAttributeController(), 'bar'], [], $request, null);
        $this->listener->onKernelControllerArguments($event);

        $response = new Response();
        $event = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $this->listener->onKernelResponse($event);

        $this->assertSame(CacheAttributeController::CLASS_SMAXAGE, $response->getMaxAge());
    }

    #[DataProvider('provideVaryHeaderScenarios')]
    public function testVaryHeaderIsMerged(array $responseVary, array $cacheVary, array $expectedVary)
    {
        $request = $this->createRequest(new Cache(vary: $cacheVary));

        $response = new Response();
        $response->setVary($responseVary);

        $listener = new CacheAttributeListener();
        $event = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $listener->onKernelResponse($event);

        $this->assertSame($expectedVary, $response->getVary());
    }

    public function testVaryHeaderOfSeveralAttributesIsMerged()
    {
        $request = new Request([], [], ['_cache' => [new Cache(vary: ['Accept']), new Cache(vary: ['accept', 'Origin'])]]);

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertSame(['accept', 'Origin'], $this->response->getVary());
    }

    public function testAttributeRespectsExplicitPrivateFromController()
    {
        $request = $this->createRequest(new Cache(public: true));
        $response = new Response();
        $response->setPrivate();

        $this->listener->onKernelResponse($this->createEventMock($request, $response));

        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testSharedMaxAgeDoesNotMakeAPrivateResponsePublic()
    {
        $request = $this->createRequest(new Cache(smaxage: 60));
        $response = new Response();
        $response->setPrivate();

        $this->listener->onKernelResponse($this->createEventMock($request, $response));

        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertSame('60', $response->headers->getCacheControlDirective('s-maxage'));
    }

    public function testResponseIsPrivateIfConfigurationIsPublicFalseAndSharedMaxAgeIsSet()
    {
        $request = $this->createRequest(new Cache(smaxage: 60, public: false));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseIsPrivateIfClassConfigurationIsPublicFalseAndMethodConfigurationSetsSharedMaxAge()
    {
        $request = new Request([], [], ['_cache' => [new Cache(public: false), new Cache(smaxage: 60)]]);

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseIsPrivateIfMethodConfigurationIsPublicFalseAndClassConfigurationSetsSharedMaxAge()
    {
        $request = new Request([], [], ['_cache' => [new Cache(smaxage: 60), new Cache(public: false)]]);

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
    }

    public function testAttributeRespectsExplicitPublicFromController()
    {
        $request = $this->createRequest(new Cache(public: false));
        $response = new Response();
        $response->setPublic();

        $this->listener->onKernelResponse($this->createEventMock($request, $response));

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($response->headers->hasCacheControlDirective('private'));
    }

    public static function provideVaryHeaderScenarios(): \Traversable
    {
        yield 'no vary headers at all' => [
            'responseVary' => [],
            'cacheVary' => ['X-Foo'],
            'expectedVary' => ['X-Foo'],
        ];
        yield 'response varies on Accept-Language' => [
            'responseVary' => ['Accept-Language'],
            'cacheVary' => ['X-Bar'],
            'expectedVary' => ['Accept-Language', 'X-Bar'],
        ];
        yield 'response varies on several headers' => [
            'responseVary' => ['Accept', 'User-Agent'],
            'cacheVary' => ['X-Baz'],
            'expectedVary' => ['Accept', 'User-Agent', 'X-Baz'],
        ];
        yield 'header names are compared case-insensitively' => [
            'responseVary' => ['accept'],
            'cacheVary' => ['Accept', 'Origin'],
            'expectedVary' => ['accept', 'Origin'],
        ];
        yield 'cache vary is empty' => [
            'responseVary' => ['X-Existing'],
            'cacheVary' => [],
            'expectedVary' => ['X-Existing'],
        ];
        yield 'response varies on *' => [
            'responseVary' => ['*'],
            'cacheVary' => ['X-Foo'],
            'expectedVary' => ['*'],
        ];
        yield 'cache varies on *' => [
            'responseVary' => ['Accept'],
            'cacheVary' => ['*'],
            'expectedVary' => ['*'],
        ];
    }

    #[DataProvider('provideCacheIfCases')]
    public function testCacheAppliedOnlyWhenIfEvaluatesToTrue(string|\Closure $if1, string|\Closure $if2, bool $sMaxAge, bool $public, bool $maxAge, bool $private)
    {
        $entity = new TestEntity();

        $request = $this->createRequest(
            new Cache(smaxage: '1 days', public: true, if: $if1),
            new Cache(maxage: '10 days', public: false, if: $if2),
        );

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), [new TestController(true), '__invoke'], [$entity], $request, null);
        $listener->onKernelControllerArguments($controllerArgumentsEvent);

        $controllerResponse = $controllerArgumentsEvent->getController()($entity);
        $responseEvent = new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $controllerResponse);
        $listener->onKernelResponse($responseEvent);

        $response = $responseEvent->getResponse();

        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame($sMaxAge, $response->headers->hasCacheControlDirective('s-maxage'));
        $this->assertSame($public, $response->headers->hasCacheControlDirective('public'));
        $this->assertSame($maxAge, $response->headers->hasCacheControlDirective('max-age'));
        $this->assertSame($private, $response->headers->hasCacheControlDirective('private'));
    }

    public static function provideCacheIfCases(): iterable
    {
        yield 'expression' => [
            'args["test"].getId() <= 0',
            'args["test"].getId() > 0',
            false,
            false,
            true,
            true,
        ];

        yield 'expression using a constant' => [
            'constant("PHP_INT_SIZE") <= 0',
            'constant("PHP_INT_SIZE") > 0',
            false,
            false,
            true,
            true,
        ];

        yield 'expression accessing controller' => [
            'this.cache',
            'not this.cache',
            true,
            true,
            false,
            false,
        ];

        yield 'closure' => [
            static fn (array $arguments, Request $request, ?object $controller): bool => $arguments['test']->getDate() <= new \DateTimeImmutable(),
            static fn (array $arguments, Request $request, ?object $controller): bool => $arguments['test']->getDate() > new \DateTimeImmutable(),
            true,
            true,
            false,
            false,
        ];

        yield 'closure accessing controller' => [
            static fn (array $arguments, Request $request, ?object $controller) => $controller->cache,
            static fn (array $arguments, Request $request, ?object $controller): bool => !$controller->cache,
            true,
            true,
            false,
            false,
        ];
    }

    public function testErrorIsThrownWhenIfEvaluatesToNonBool()
    {
        $entity = new TestEntity();

        $request = $this->createRequest(
            new Cache(smaxage: '1 days', public: true, if: static fn (array $arguments, Request $request): string => 'foo'),
        );

        $listener = new CacheAttributeListener();
        $controllerArgumentsEvent = new ControllerArgumentsEvent($this->getKernel(), static fn (TestEntity $test): Response => new Response(), [$entity], $request, null);

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage(\sprintf('The value of the "$if" option of the "%s" attribute must evaluate to a boolean, "string" given.', Cache::class));

        $listener->onKernelControllerArguments($controllerArgumentsEvent);
    }

    public function testTargetedAttributeSetsTargetedCacheControl()
    {
        $request = $this->createRequest(
            new Cache(maxage: 300, public: true),
            new Cache(maxage: '1 hour', public: true, mustRevalidate: true, staleWhileRevalidate: 60, staleIfError: '1 day', target: 'CDN'),
        );

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertSame('max-age=300, public', $this->response->headers->get('Cache-Control'));
        $this->assertSame('max-age=3600, must-revalidate, public, stale-if-error=86400, stale-while-revalidate=60', $this->response->headers->get('CDN-Cache-Control'));
    }

    public function testTargetedAttributeEventSetsTargetedCacheControl()
    {
        $request = new Request();
        $request->attributes->set('_controller', #[Cache(maxage: 3600, public: false, noStore: true, target: 'CDN')] static fn (): Response => new Response());

        $response = $this->createKernel()->handle($request);

        $this->assertSame('max-age=3600, no-store, private', $response->headers->get('CDN-Cache-Control'));
        $this->assertFalse($response->headers->hasCacheControlDirective('max-age'));
        $this->assertFalse($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testTargetedAttributeDoesNotOverrideDirectivesAlreadySet()
    {
        $request = $this->createRequest(
            new Cache(maxage: 3600, public: true, staleWhileRevalidate: 60, staleIfError: 60, target: 'CDN'),
            new Cache(staleWhileRevalidate: 30, target: 'CDN'),
        );
        $this->response->cacheControl('CDN')->setMaxAge(600)->setPrivate();

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertSame('max-age=600, private, stale-if-error=60, stale-while-revalidate=30', $this->response->headers->get('CDN-Cache-Control'));
    }

    public function testTargetedAttributeSetsEachTarget()
    {
        $request = $this->createRequest(new Cache(maxage: 3600, staleIfError: 60, target: ['CDN', 'Fastly']));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertFalse($this->response->headers->hasCacheControlDirective('max-age'));
        $this->assertSame('max-age=3600, stale-if-error=60', $this->response->headers->get('CDN-Cache-Control'));
        $this->assertSame('max-age=3600, stale-if-error=60', $this->response->headers->get('Fastly-Cache-Control'));
    }

    public function testTargetedAttributeDoesNotOverrideDirectivesAlreadySetPerTarget()
    {
        $request = $this->createRequest(
            new Cache(maxage: 3600, staleIfError: 60, target: ['CDN', 'Fastly']),
            new Cache(maxage: 60, target: 'Fastly'),
        );
        $this->response->cacheControl('CDN')->setMaxAge(600);

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertSame('max-age=600, stale-if-error=60', $this->response->headers->get('CDN-Cache-Control'));
        $this->assertSame('max-age=60, stale-if-error=60', $this->response->headers->get('Fastly-Cache-Control'));
    }

    public function testTargetedAttributeIsIgnoredWhenIfIsFalse()
    {
        $request = $this->createRequest(new Cache(maxage: 3600, if: false, target: 'CDN'));

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertFalse($this->response->headers->has('CDN-Cache-Control'));
    }

    #[TestWith(['private', 'max-age=60, private'])]
    #[TestWith(['no-store', 'max-age=60, no-store, private'])]
    public function testTargetedAttributeDoesNotMakeCacheableAResponseThatIsNotStorableBySharedCaches(string $directive, string $expected)
    {
        $request = $this->createRequest(
            new Cache(maxage: 60),
            new Cache(maxage: 3600, public: true, noStore: false, target: ['CDN', 'Fastly']),
        );
        $this->response->headers->addCacheControlDirective($directive);

        $this->listener->onKernelResponse($this->createEventMock($request, $this->response));

        $this->assertSame($expected, $this->response->headers->get('Cache-Control'));
        $this->assertSame($expected, $this->response->headers->get('CDN-Cache-Control'));
        $this->assertSame($expected, $this->response->headers->get('Fastly-Cache-Control'));
    }

    #[DataProvider('provideControllersWithAResponseNotStorableBySharedCaches')]
    public function testKernelDoesNotLetTargetedAttributesMakeCacheableAResponseThatIsNotStorableBySharedCaches(\Closure $controller, string $expected)
    {
        $request = new Request();
        $request->attributes->set('_controller', $controller);

        $response = $this->createKernel()->handle($request);

        $this->assertSame($expected, $response->headers->get('Cache-Control'));
        $this->assertSame($expected, $response->headers->get('CDN-Cache-Control'));
    }

    public static function provideControllersWithAResponseNotStorableBySharedCaches(): iterable
    {
        yield 'private' => [#[Cache(maxage: 3600, target: 'CDN')] static fn (): Response => (new Response())->setPrivate(), 'private'];
        yield 'private and public target' => [#[Cache(maxage: 3600, public: true, target: 'CDN')] static fn (): Response => (new Response())->setPrivate(), 'private'];
        yield 'no-store' => [#[Cache(maxage: 3600, target: 'CDN')] static fn (): Response => new Response('', 200, ['Cache-Control' => 'no-store']), 'no-store, private'];
        yield 'no-store and no-store false target' => [#[Cache(maxage: 3600, noStore: false, target: 'CDN')] static fn (): Response => new Response('', 200, ['Cache-Control' => 'no-store']), 'no-store, private'];
        yield 'target declared last' => [#[Cache(maxage: 60)] #[Cache(maxage: 3600, target: 'CDN')] static fn (): Response => (new Response())->setPrivate(), 'max-age=60, private'];
        yield 'target declared first' => [#[Cache(maxage: 3600, target: 'CDN')] #[Cache(maxage: 60)] static fn (): Response => (new Response())->setPrivate(), 'max-age=60, private'];
        yield 'same target twice' => [#[Cache(maxage: 3600, target: 'CDN')] #[Cache(staleIfError: 60, target: 'CDN')] static fn (): Response => (new Response())->setPrivate(), 'private'];
        yield 'target with if expression' => [#[Cache(maxage: 3600, target: 'CDN', if: 'true')] static fn (): Response => (new Response())->setPrivate(), 'private'];
        yield 'target and etag' => [#[Cache(etag: '"12345"')] #[Cache(maxage: 3600, target: 'CDN')] static fn (): Response => (new Response())->setPrivate(), 'private'];
    }

    #[DataProvider('provideControllersWithTargetedCacheControl')]
    public function testKernelAppliesTargetedAttributesWhenTheControllerLetsSharedCachesStoreTheResponse(\Closure $controller, string $expectedCacheControl, string $expectedCdnCacheControl)
    {
        $request = new Request();
        $request->attributes->set('_controller', $controller);

        $response = $this->createKernel()->handle($request);

        $this->assertSame($expectedCacheControl, $response->headers->get('Cache-Control'));
        $this->assertSame($expectedCdnCacheControl, $response->headers->get('CDN-Cache-Control'));
    }

    public static function provideControllersWithTargetedCacheControl(): iterable
    {
        yield 'public false declared first' => [#[Cache(maxage: 60, public: false)] #[Cache(maxage: 3600, target: 'CDN')] static fn (): Response => new Response(), 'max-age=60, private', 'max-age=3600'];
        yield 'public false declared last' => [#[Cache(maxage: 3600, target: 'CDN')] #[Cache(maxage: 60, public: false)] static fn (): Response => new Response(), 'max-age=60, private', 'max-age=3600'];
        yield 'no-store true' => [#[Cache(noStore: true)] #[Cache(maxage: 3600, target: 'CDN')] static fn (): Response => new Response(), 'no-store, private', 'max-age=3600'];
        yield 'targeted field set by the controller' => [#[Cache(staleIfError: 60, target: 'CDN')] static function () {
            $response = (new Response())->setPrivate();
            $response->cacheControl('CDN')->setMaxAge(600);

            return $response;
        }, 'private', 'max-age=600, stale-if-error=60'];
    }

    public function testKernelSetsTheCacheHeadersOnANotModifiedResponse()
    {
        $request = new Request();
        $request->headers->set('If-None-Match', '"'.hash('sha256', '12345').'"');
        $request->attributes->set('_controller', #[Cache(maxage: 60, public: true, etag: '"12345"')] static fn (): Response => new Response());

        $response = $this->createKernel()->handle($request);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('max-age=60, public', $response->headers->get('Cache-Control'));
    }

    public function testKernelEvaluatesTheAttributeForEachRequest()
    {
        $kernel = $this->createKernel();
        $etags = [];

        foreach (['1', '2'] as $id) {
            $request = new Request();
            $request->attributes->set('_controller', [new CacheAttributeController(), 'etag']);
            $request->attributes->set('id', $id);
            $etags[] = $kernel->handle($request)->getEtag();
        }

        $this->assertSame(['"'.hash('sha256', '1').'"', '"'.hash('sha256', '2').'"'], $etags);
    }

    #[DataProvider('provideControllersWithPrivateResponse')]
    public function testKernelKeepsTheResponsePrivateWhenAnAttributeSetsSharedMaxAge(\Closure $controller)
    {
        $request = new Request();
        $request->attributes->set('_controller', $controller);

        $response = $this->createKernel()->handle($request);

        $this->assertSame('private, s-maxage=60', $response->headers->get('Cache-Control'));
    }

    public static function provideControllersWithPrivateResponse(): iterable
    {
        yield 'private response' => [#[Cache(smaxage: 60)] static fn (): Response => (new Response())->setPrivate()];
        yield 'public false' => [#[Cache(smaxage: 60, public: false)] static fn (): Response => new Response()];
        yield 'public false first' => [#[Cache(public: false)] #[Cache(smaxage: 60)] static fn (): Response => new Response()];
        yield 'public false last' => [#[Cache(smaxage: 60)] #[Cache(public: false)] static fn (): Response => new Response()];
    }

    public function testKernelIgnoresTheAttributesDeclaredAfterOneThatDeniesTheRequest()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS.'.'.Baz::class, static fn (): never => throw new NotFoundHttpException());
        $dispatcher->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 404)));

        $request = new Request();
        $request->attributes->set('_controller', #[Baz] #[Cache(public: true, smaxage: 600, if: 'false')] #[Cache(etag: '"12345"')] static fn (): Response => new Response());

        $response = $this->createKernel($dispatcher)->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
        $this->assertFalse($response->headers->has('ETag'));
    }

    #[TestWith([[]])]
    #[TestWith([['If-None-Match' => '*']])]
    public function testKernelIgnoresTheAttributesDeclaredBeforeOneThatDeniesTheRequest(array $headers)
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS.'.'.Baz::class, static fn (): never => throw new NotFoundHttpException());
        $dispatcher->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 404)));

        $request = new Request();
        $request->headers->add($headers);
        $request->attributes->set('_controller', #[Cache(public: true, smaxage: 600, etag: '"12345"')] #[Baz] static fn (): Response => new Response());

        $response = $this->createKernel($dispatcher)->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
        $this->assertFalse($response->headers->has('ETag'));
    }

    public function testKernelHandlesTheAttributesDeclaredAfterCacheBeforeAnsweringNotModified()
    {
        $handled = false;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS.'.'.Baz::class, static function () use (&$handled) { $handled = true; });

        $request = new Request();
        $request->headers->set('If-None-Match', '*');
        $request->attributes->set('_controller', #[Cache(etag: '"12345"')] #[Baz] static fn (): Response => new Response('foo'));

        $response = $this->createKernel($dispatcher)->handle($request);

        $this->assertTrue($handled);
        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('"'.hash('sha256', '12345').'"', $response->getEtag());
    }

    public function testKernelEvaluatesAllTheAttributesBeforeAnsweringNotModified()
    {
        $request = new Request();
        $request->headers->set('If-None-Match', '"'.hash('sha256', '12345').'"');
        $request->attributes->set('date', new \DateTimeImmutable('Fri, 23 Aug 2013 00:00:00 GMT'));
        $request->attributes->set('_controller', #[Cache(etag: '"12345"')] #[Cache(maxage: 60, public: true, lastModified: 'request.attributes.get("date")')] static fn (): Response => new Response());

        $response = $this->createKernel()->handle($request);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('max-age=60, public', $response->headers->get('Cache-Control'));
        $this->assertSame('Fri, 23 Aug 2013 00:00:00 GMT', $response->headers->get('Last-Modified'));
    }

    #[DataProvider('provideControllersThatHandleTheFailureOfAnAttribute')]
    public function testKernelCallsTheControllerThatHandlesTheFailureOfAnAttributeInsteadOfAnsweringNotModified(\Closure $controller)
    {
        $request = new Request();
        $request->headers->set('If-None-Match', '*');
        $request->attributes->set('_controller', $controller);

        $response = $this->createKernel()->handle($request);

        $this->assertSame(403, $response->getStatusCode());
    }

    public static function provideControllersThatHandleTheFailureOfAnAttribute(): iterable
    {
        yield 'cache first' => [#[Cache(etag: '"12345"')] #[IsSignatureValid] static fn (?SignedUriException $e = null): Response => new Response('', $e ? 403 : 200)];
        yield 'cache last' => [#[IsSignatureValid] #[Cache(etag: '"12345"')] static fn (?SignedUriException $e = null): Response => new Response('', $e ? 403 : 200)];
    }

    private function createKernel(EventDispatcher $dispatcher = new EventDispatcher()): HttpKernel
    {
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER_ARGUMENTS => [Cache::class => true, Baz::class => true, IsSignatureValid::class => true],
            KernelEvents::RESPONSE => [Cache::class => true],
        ]));
        $dispatcher->addSubscriber($this->listener);
        $dispatcher->addSubscriber(new IsSignatureValidAttributeListener(new UriSigner('foobar')));

        return new HttpKernel($dispatcher, new ControllerResolver(), new RequestStack(), new ArgumentResolver());
    }

    private function createRequest(Cache ...$cache): Request
    {
        return new Request([], [], ['_cache' => $cache]);
    }

    private function createEventMock(Request $request, Response $response): ResponseEvent
    {
        return new ResponseEvent($this->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    }

    private function getKernel(): Stub&HttpKernelInterface
    {
        return $this->createStub(HttpKernelInterface::class);
    }
}

class TestEntity
{
    public function getDate()
    {
        return new \DateTimeImmutable('Fri, 23 Aug 2013 00:00:00 GMT');
    }

    public function getId()
    {
        return '12345';
    }
}

class TestController
{
    public function __construct(public bool $cache)
    {
    }

    public function __invoke(TestEntity $test)
    {
        return new Response();
    }
}
