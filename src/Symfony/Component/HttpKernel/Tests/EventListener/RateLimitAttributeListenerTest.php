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
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\CacheAttributeListener;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\EventListener\RateLimitAttributeListener;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Tests\HttpCache\HttpCacheTestCase;
use Symfony\Component\RateLimiter\Event\RateLimitExceededEvent;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\Policy\FixedWindowPolicy;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\Policy\SlidingWindowPolicy;
use Symfony\Component\RateLimiter\Policy\TokenBucketPolicy;
use Symfony\Component\RateLimiter\RateLimit as RateLimitResult;
use Symfony\Component\RateLimiter\RateLimiterBuilder;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\Service\ServiceProviderInterface;

class RateLimitAttributeListenerTest extends TestCase
{
    private function makeListener(bool $accept = true): RateLimitAttributeListener
    {
        $result = new RateLimitResult($accept ? 4 : 0, new \DateTimeImmutable($accept ? 'now' : '+1 minute'), $accept, 5, new \DateTimeImmutable('+1 minute'));

        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn($result);

        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($limiter);

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        return new RateLimitAttributeListener($locator);
    }

    private function makeListenerCapturingKey(?string &$usedKey): RateLimitAttributeListener
    {
        $result = new RateLimitResult(4, new \DateTimeImmutable('now'), true, 5, new \DateTimeImmutable('+1 minute'));

        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn($result);

        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturnCallback(static function (string $key) use ($limiter, &$usedKey) {
            $usedKey = $key;

            return $limiter;
        });

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        return new RateLimitAttributeListener($locator);
    }

    private function makeEvent(RateLimit $attribute, Request $request, ?ExpressionLanguage $el = null): ControllerAttributeEvent
    {
        return new ControllerAttributeEvent($attribute, new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            static fn () => null,
            [],
            $request,
            null,
        ), $el);
    }

    private function makeControllerEvent(RateLimit $attribute, Request $request, ?ExpressionLanguage $el = null): ControllerAttributeEvent
    {
        return new ControllerAttributeEvent($attribute, new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            static fn () => null,
            $request,
            null,
        ), $el);
    }

    private function makeResponseEvent(Request $request, Response $response, int $requestType = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $requestType, $response);
    }

    public function testAccepted()
    {
        $this->makeListener()->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), Request::create('/')));
        $this->addToAssertionCount(1);
    }

    public function testAcceptedSetsRateLimitHeadersOnResponse()
    {
        $listener = $this->makeListener();
        $request = Request::create('/');

        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        $response = new Response();
        $listener->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('4', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertThat((int) $response->headers->get('X-RateLimit-Reset'), $this->logicalAnd($this->greaterThan(time() + 50), $this->lessThanOrEqual(time() + 61)));
    }

    public function testAddingHeadersMarksResponsePrivate()
    {
        $listener = $this->makeListener();
        $request = Request::create('/');

        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        $response = new Response();
        $response->setPublic();
        $response->setMaxAge(3600);

        $listener->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseWithoutHeadersKeepsItsCacheControl()
    {
        $listener = $this->makeListener();
        $response = new Response();
        $response->setPublic();

        $listener->onKernelResponse($this->makeResponseEvent(Request::create('/'), $response));

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    public function testRealFixedWindowLimiterHeaderSequenceAcrossCalls()
    {
        $factory = new RateLimiterFactory([
            'id' => 'api',
            'policy' => 'fixed_window',
            'limit' => 5,
            'interval' => '1 minute',
        ], new InMemoryStorage());

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        $listener = new RateLimitAttributeListener($locator);
        $resetAt = null;

        foreach ([4, 3, 2, 1, 0] as $remaining) {
            $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
            $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

            $response = new Response();
            $listener->onKernelResponse($this->makeResponseEvent($request, $response));

            // the reset is the window's end, then stays constant for every call within the window
            $resetAt ??= (int) $response->headers->get('X-RateLimit-Reset');
            $this->assertEqualsWithDelta(time() + 60, $resetAt, 1);

            $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) $remaining, $response->headers->get('X-RateLimit-Remaining'));
            $this->assertSame($resetAt, (int) $response->headers->get('X-RateLimit-Reset'));
        }

        $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
        try {
            $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));
            $this->fail('Expected TooManyRequestsHttpException');
        } catch (TooManyRequestsHttpException) {
        }

        $response = new Response('', 429);
        $listener->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertSame($resetAt, (int) $response->headers->get('X-RateLimit-Reset'));
    }

    public function testNoLimitStackedWithBoundedLimiterOnlyBoundedOneIsReported()
    {
        $request = Request::create('/');

        $bounded = $this->makeListenerWithResult('bounded', new RateLimitResult(2, new \DateTimeImmutable('now'), true, 5, new \DateTimeImmutable('+1 minute')));
        $bounded->onKernelControllerAttribute($this->makeEvent(new RateLimit('bounded', exposeHeaders: true), $request));

        $unboundedFactory = $this->createStub(RateLimiterFactoryInterface::class);
        $unboundedFactory->method('create')->willReturn(new NoLimiter());
        $unboundedLocator = $this->createStub(ServiceProviderInterface::class);
        $unboundedLocator->method('has')->willReturn(true);
        $unboundedLocator->method('get')->willReturn($unboundedFactory);
        $unboundedLocator->method('getProvidedServices')->willReturn(['unbounded' => RateLimiterFactoryInterface::class]);
        (new RateLimitAttributeListener($unboundedLocator))->onKernelControllerAttribute($this->makeEvent(new RateLimit('unbounded', exposeHeaders: true), $request));

        $response = new Response();
        $bounded->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('2', $response->headers->get('X-RateLimit-Remaining'));
    }

    private function makeListenerWithResult(string $limiterName, RateLimitResult $result): RateLimitAttributeListener
    {
        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn($result);

        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($limiter);

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn([$limiterName => RateLimiterFactoryInterface::class]);

        return new RateLimitAttributeListener($locator);
    }

    public function testRejectedLimiterOverridesAcceptedEvenWithHigherRemainingCalls()
    {
        $request = Request::create('/');

        $accepted = $this->makeListenerWithResult('api', new RateLimitResult(1, new \DateTimeImmutable('now'), true, 5, new \DateTimeImmutable('+1 minute')));
        $accepted->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        // rejected despite a higher remaining count: it didn't have enough tokens for this call
        $rejected = $this->makeListenerWithResult('other', new RateLimitResult(3, new \DateTimeImmutable('+2 minutes'), false, 5, new \DateTimeImmutable('+2 minutes')));

        try {
            $rejected->onKernelControllerAttribute($this->makeEvent(new RateLimit('other', exposeHeaders: true), $request));
            $this->fail('Expected TooManyRequestsHttpException');
        } catch (TooManyRequestsHttpException) {
        }

        $response = new Response('', 429);
        $accepted->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('3', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testHeadersFalseSuppressesHeaders()
    {
        $listener = $this->makeListener();
        $request = Request::create('/');

        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: false), $request));

        $response = new Response();
        $listener->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertFalse($response->headers->has('X-RateLimit-Limit'));
    }

    public function testHeadersFalseExcludesLimiterEvenWhenMoreRestrictive()
    {
        $request = Request::create('/');

        // tighter, but opted out of exposing its state
        $sensitive = $this->makeListenerWithResult('login', new RateLimitResult(1, new \DateTimeImmutable('now'), true, 5, new \DateTimeImmutable('+1 minute')));
        $sensitive->onKernelControllerAttribute($this->makeEvent(new RateLimit('login', exposeHeaders: false), $request));

        $generic = $this->makeListenerWithResult('api', new RateLimitResult(90, new \DateTimeImmutable('now'), true, 100, new \DateTimeImmutable('+1 minute')));
        $generic->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        $response = new Response();
        $generic->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertSame('100', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('90', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testHeadersFalseOnRejectingLimiterStillThrowsWithRetryAfterButNoRateLimitHeaders()
    {
        $request = Request::create('/');

        $sensitive = $this->makeListenerWithResult('login', new RateLimitResult(0, new \DateTimeImmutable('+1 minute'), false, 5));

        try {
            $sensitive->onKernelControllerAttribute($this->makeEvent(new RateLimit('login', exposeHeaders: false), $request));
            $this->fail('Expected TooManyRequestsHttpException');
        } catch (TooManyRequestsHttpException $e) {
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        }

        $response = new Response('', 429);
        $sensitive->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertFalse($response->headers->has('X-RateLimit-Limit'));
    }

    public function testAppPresetHeaderKeepsTheWholeTripletUntouched()
    {
        $listener = $this->makeListener();
        $request = Request::create('/');

        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        $response = new Response();
        $response->setPublic();
        $response->headers->set('X-RateLimit-Limit', 'custom');
        $listener->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertSame('custom', $response->headers->get('X-RateLimit-Limit'));
        $this->assertFalse($response->headers->has('X-RateLimit-Remaining'));
        $this->assertFalse($response->headers->has('X-RateLimit-Reset'));
        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    public function testUnrelatedRequestAttributeIsIgnored()
    {
        $listener = $this->makeListener();
        $request = Request::create('/');
        $request->attributes->set(RateLimitAttributeListener::RATE_LIMIT_ATTRIBUTE, 'a route default');

        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        $response = new Response();
        $listener->onKernelResponse($this->makeResponseEvent($request, $response));

        // the route default is replaced, not dereferenced
        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('4', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testRejectingLimiterWithoutResetTimeSuppressesAnotherLimitersHeaders()
    {
        $request = Request::create('/');

        $accepted = $this->makeListenerWithResult('api', new RateLimitResult(90, new \DateTimeImmutable('now'), true, 100, new \DateTimeImmutable('+1 minute')));
        $accepted->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', exposeHeaders: true), $request));

        // a limiter with no reset time never becomes the candidate, so it must clear the accepted one
        $rejected = $this->makeListenerWithResult('other', new RateLimitResult(0, new \DateTimeImmutable('+1 minute'), false, 5));

        try {
            $rejected->onKernelControllerAttribute($this->makeEvent(new RateLimit('other', exposeHeaders: true), $request));
            $this->fail('Expected TooManyRequestsHttpException');
        } catch (TooManyRequestsHttpException) {
        }

        $response = new Response('', 429);
        $accepted->onKernelResponse($this->makeResponseEvent($request, $response));

        $this->assertFalse($response->headers->has('X-RateLimit-Limit'));
    }

    private function makeRealKernel(array $config, bool $withErrorHandling = false): HttpKernel
    {
        return $this->makeRealKernelWithLimiters(['api' => $config], $withErrorHandling);
    }

    /**
     * @param array<string, array<string, mixed>> $configByName
     */
    private function makeRealKernelWithLimiters(array $configByName, bool $withErrorHandling = false): HttpKernel
    {
        $factories = [];
        foreach ($configByName as $name => $config) {
            $factories[$name] = new RateLimiterFactory(array_replace($config, ['id' => $name]), new InMemoryStorage());
        }

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturnCallback(static fn (string $id): bool => isset($factories[$id]));
        $locator->method('get')->willReturnCallback(static fn (string $id): RateLimiterFactory => $factories[$id]);
        $locator->method('getProvidedServices')->willReturn(array_map(static fn (): string => RateLimiterFactoryInterface::class, $factories));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER_ARGUMENTS => [RateLimit::class => true],
        ]));
        $dispatcher->addSubscriber(new RateLimitAttributeListener($locator));

        if ($withErrorHandling) {
            // a non-error response makes handleThrowable() stamp the 429 and Retry-After itself
            $dispatcher->addSubscriber(new ErrorListener(static fn () => new Response('error')));
        }

        return new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());
    }

    private function handleThrough(HttpKernel $kernel, object $controller): Response
    {
        $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
        $request->attributes->set('_controller', $controller);

        return $kernel->handle($request);
    }

    public static function policyProvider(): iterable
    {
        yield 'fixed_window' => [['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute']];
        yield 'sliding_window' => [['policy' => 'sliding_window', 'limit' => 5, 'interval' => '1 minute']];
        yield 'token_bucket' => [['policy' => 'token_bucket', 'limit' => 5, 'rate' => ['interval' => '1 minute', 'amount' => 1]]];
    }

    #[DataProvider('policyProvider')]
    public function testHeadersReachTheResponseThroughARealKernelDispatch(array $config)
    {
        $kernel = $this->makeRealKernel($config);

        foreach ([4, 3] as $remaining) {
            $response = $this->handleThrough($kernel, new RateLimitedController());

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) $remaining, $response->headers->get('X-RateLimit-Remaining'));
            $reset = (int) $response->headers->get('X-RateLimit-Reset') - time();
            $this->assertGreaterThan(0, $reset);
            $this->assertLessThanOrEqual(121, $reset);
        }
    }

    public function testAttributeExtendingRateLimitIsAppliedThroughARealKernel()
    {
        $kernel = $this->makeRealKernel(['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute']);

        $response = $this->handleThrough($kernel, new ExtendedRateLimitController());

        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('4', $response->headers->get('X-RateLimit-Remaining'));
    }

    #[DataProvider('policyProvider')]
    public function testSharedCacheDoesNotServeOneClientsQuotaToAnother(array $config)
    {
        $kernel = $this->makeRealKernel(array_replace($config, ['limit' => 100]));
        $storeDir = sys_get_temp_dir().'/sf_ratelimit_cache_'.bin2hex(random_bytes(6));
        $cache = new HttpCache($kernel, new Store($storeDir));

        $makeRequest = static function (string $ip) {
            $r = Request::create('/', server: ['REMOTE_ADDR' => $ip]);
            $r->attributes->set('_controller', new PubliclyCacheableRateLimitedController());

            return $r;
        };

        try {
            // a literal key puts both clients on one counter, so a leak shows as a stale number
            $a = $cache->handle($makeRequest('1.1.1.1'));
            $b = $cache->handle($makeRequest('2.2.2.2'));
        } finally {
            HttpCacheTestCase::clearDirectory($storeDir);
            @rmdir($storeDir);
        }

        $this->assertSame('99', $a->headers->get('X-RateLimit-Remaining'));
        $this->assertSame('98', $b->headers->get('X-RateLimit-Remaining'), 'client B must consume its own call, not be served A\'s cached counters');
        $this->assertTrue($a->headers->hasCacheControlDirective('private'));
        $this->assertFalse($a->headers->hasCacheControlDirective('public'));
    }

    public function testCacheAttributeCannotReShareThePerClientHeaders()
    {
        $factory = new RateLimiterFactory(['id' => 'api', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'], new InMemoryStorage());

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER_ARGUMENTS => [RateLimit::class => true, Cache::class => true],
            KernelEvents::RESPONSE => [Cache::class => true],
        ]));
        $dispatcher->addSubscriber(new CacheAttributeListener());
        $dispatcher->addSubscriber(new RateLimitAttributeListener($locator));

        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());
        $response = $this->handleThrough($kernel, new CachedRateLimitedController());

        // #[Cache] processes the response at priority 10000, so the listener runs after it and privacy wins
        $this->assertSame('4', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    #[DataProvider('policyProvider')]
    public function testRejectionThroughARealKernelKeepsTheHeadersOnThe429(array $config)
    {
        // limit 1 so the second call is always the rejection, whatever the policy
        $kernel = $this->makeRealKernel(array_replace($config, ['limit' => 1]), true);

        $accepted = $this->handleThrough($kernel, new RateLimitedController());
        $rejected = $this->handleThrough($kernel, new RateLimitedController());

        $this->assertSame(200, $accepted->getStatusCode());
        $this->assertSame(429, $rejected->getStatusCode());

        // Retry-After is a plain delta in seconds, never an epoch
        $this->assertLessThanOrEqual(3600, (int) $rejected->headers->get('Retry-After'));
        $this->assertGreaterThan(0, (int) $rejected->headers->get('Retry-After'));

        $this->assertSame('1', $rejected->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $rejected->headers->get('X-RateLimit-Remaining'));
        $this->assertGreaterThan(time(), (int) $rejected->headers->get('X-RateLimit-Reset'));
        $this->assertTrue($rejected->headers->hasCacheControlDirective('private'));
    }

    public function testStackedLimitersThroughARealKernelReportTheTightestOne()
    {
        $kernel = $this->makeRealKernelWithLimiters([
            'generous' => ['policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 minute'],
            'tight' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'],
        ]);

        $first = $this->handleThrough($kernel, new StackedRateLimitController());
        $this->assertSame('5', $first->headers->get('X-RateLimit-Limit'), 'the tight limiter is reported, not the generous one');
        $this->assertSame('4', $first->headers->get('X-RateLimit-Remaining'));

        $second = $this->handleThrough($kernel, new StackedRateLimitController());
        $this->assertSame('3', $second->headers->get('X-RateLimit-Remaining'));
    }

    public function testStackedLimitersThroughARealKernelNormalizeByTokenCost()
    {
        $kernel = $this->makeRealKernelWithLimiters([
            'cheap' => ['policy' => 'fixed_window', 'limit' => 1000, 'interval' => '1 minute'],
            // 10 calls left at 10 tokens each, so this is the tighter one despite the bigger limit
            'pricey' => ['policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 minute'],
        ]);

        $response = $this->handleThrough($kernel, new StackedTokenCostController());

        $this->assertSame('10', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('9', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testStackedRejectingLimiterSpeaksForThe429ThroughARealKernel()
    {
        $kernel = $this->makeRealKernelWithLimiters([
            'generous' => ['policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 minute'],
            'tight' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
        ], true);

        $this->handleThrough($kernel, new StackedRateLimitController());
        $rejected = $this->handleThrough($kernel, new StackedRateLimitController());

        $this->assertSame(429, $rejected->getStatusCode());
        $this->assertSame('1', $rejected->headers->get('X-RateLimit-Limit'), 'the rejecting limiter, not the generous one');
        $this->assertSame('0', $rejected->headers->get('X-RateLimit-Remaining'));

        // the reset and Retry-After describe the same limiter, so they must not contradict
        $resetIn = (int) $rejected->headers->get('X-RateLimit-Reset') - time();
        $this->assertGreaterThanOrEqual((int) $rejected->headers->get('Retry-After') - 1, $resetIn);
    }

    public function testStackedRejectingOptedOutLimiterLeaksNothingThroughARealKernel()
    {
        $kernel = $this->makeRealKernelWithLimiters([
            'generous' => ['policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 minute'],
            'tight' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'],
        ], true);

        $this->handleThrough($kernel, new StackedRejectingOptedOutController());
        $rejected = $this->handleThrough($kernel, new StackedRejectingOptedOutController());

        $this->assertSame(429, $rejected->getStatusCode());
        $this->assertNotNull($rejected->headers->get('Retry-After'));
        $this->assertFalse($rejected->headers->has('X-RateLimit-Limit'), 'an opted-out limiter must not leak through its sibling');
        $this->assertFalse($rejected->headers->has('X-RateLimit-Remaining'));
        $this->assertFalse($rejected->headers->has('X-RateLimit-Reset'));
    }

    public function testOptInDefaultHoldsThroughARealKernel()
    {
        $kernel = $this->makeRealKernel(['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], true);

        $accepted = $this->handleThrough($kernel, new BareRateLimitController());

        $this->assertSame(200, $accepted->getStatusCode());
        $this->assertFalse($accepted->headers->has('X-RateLimit-Limit'));
        $this->assertFalse($accepted->headers->has('X-RateLimit-Remaining'));
        $this->assertFalse($accepted->headers->has('X-RateLimit-Reset'));
        $this->assertTrue($accepted->headers->hasCacheControlDirective('public'), 'an opted-out limiter must not force the response private');

        $rejected = $this->handleThrough($kernel, new BareRateLimitController());
        $this->assertSame(429, $rejected->getStatusCode());
        $this->assertNotNull($rejected->headers->get('Retry-After'));
    }

    public function testNoLimitPolicyThroughARealKernelEmitsNothingAndNoWarning()
    {
        $failOnWarning = static function (int $severity, string $message): bool {
            throw new \RuntimeException(\sprintf('Unexpected PHP warning: "%s".', $message));
        };

        foreach ([new RateLimitedController(), new TokenCostRateLimitController()] as $controller) {
            $kernel = $this->makeRealKernel(['policy' => 'no_limit']);

            set_error_handler($failOnWarning, \E_WARNING | \E_USER_WARNING);
            try {
                $response = $this->handleThrough($kernel, $controller);
            } finally {
                restore_error_handler();
            }

            $this->assertSame(200, $response->getStatusCode());
            $this->assertFalse($response->headers->has('X-RateLimit-Limit'), $controller::class);
            $this->assertFalse($response->headers->has('X-RateLimit-Remaining'));
            $this->assertFalse($response->headers->has('X-RateLimit-Reset'));
        }
    }

    public function testSubRequestResponseIsLeftAloneThroughARealKernel()
    {
        $kernel = $this->makeRealKernel(['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute']);

        // same client as handleThrough(), so both hit the same limiter key
        $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
        $request->attributes->set('_controller', new RateLimitedController());
        $subResponse = $kernel->handle($request, HttpKernelInterface::SUB_REQUEST);

        $this->assertFalse($subResponse->headers->has('X-RateLimit-Limit'));
        $this->assertFalse($subResponse->headers->has('X-RateLimit-Remaining'));
        $this->assertFalse($subResponse->headers->has('X-RateLimit-Reset'));

        // the limiter still ran for the fragment, only the header emission was skipped
        $mainResponse = $this->handleThrough($kernel, new RateLimitedController());
        $this->assertSame('3', $mainResponse->headers->get('X-RateLimit-Remaining'), 'the sub-request consumed one, the main request the next');
    }

    public function testRejectedThrowsWith429AndRetryAfter()
    {
        try {
            $this->makeListener(false)->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), Request::create('/')));
            $this->fail('Expected TooManyRequestsHttpException');
        } catch (TooManyRequestsHttpException $e) {
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        }
    }

    public function testRejectionThroughARealKernelIsHandedToTheControllerParameterTypedToReceiveIt()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER => [RateLimit::class => true],
            KernelEvents::CONTROLLER_ARGUMENTS => [RateLimit::class => true],
        ]));
        $dispatcher->addSubscriber($this->makeListener(false));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());

        $response = $this->handleThrough($kernel, new RateLimitedControllerReceivingTheRejection());

        $this->assertStringStartsWith('limited for ', $response->getContent());
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testDefaultKeyDoesNotDependOnTheMethod()
    {
        $listener = $this->makeListenerCapturingKey($usedKey);

        $keys = [];
        foreach (['GET', 'HEAD', 'POST', 'FOO'] as $method) {
            $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), Request::create('/login', $method, server: ['REMOTE_ADDR' => '1.2.3.4'])));
            $keys[] = $usedKey;
        }

        $this->assertSame(['1.2.3.4~/login'], array_unique($keys));
    }

    #[DataProvider('provideDefaultKeyPathCases')]
    public function testDefaultKeyNormalizesThePercentEncoding(string $path, string $expectedKey)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), Request::create($path, 'POST', [], [], [], ['REMOTE_ADDR' => '1.2.3.4'])));

        $this->assertSame($expectedKey, $usedKey);
    }

    public static function provideDefaultKeyPathCases(): iterable
    {
        yield 'plain' => ['/login', '1.2.3.4~/login'];
        yield 'encoded letter' => ['/l%6Fgin', '1.2.3.4~/login'];
        yield 'lowercase hex' => ['/l%6fgin', '1.2.3.4~/login'];
        yield 'fully encoded' => ['/%6C%6F%67%69%6E', '1.2.3.4~/login'];
        yield 'encoded slash' => ['/users/a%2fb', '1.2.3.4~/users/a/b'];
        yield 'space and control characters' => ['/users/a%20b%0A%00', '1.2.3.4~/users/a%20b%0A%00'];
        yield 'invalid UTF-8' => ['/users/%ff', '1.2.3.4~/users/%FF'];
        yield 'raw invalid UTF-8' => ["/users/\xff", '1.2.3.4~/users/%FF'];
        yield 'UTF-8' => ['/caf%c3%a9', '1.2.3.4~/caf%C3%A9'];
        yield 'raw UTF-8' => ["/caf\xc3\xa9", '1.2.3.4~/caf%C3%A9'];
        yield 'plus is not a space' => ['/users/a+b', '1.2.3.4~/users/a%2Bb'];
        yield 'decoded only once' => ['/l%256Fgin', '1.2.3.4~/l%256Fgin'];
    }

    #[DataProvider('provideDefaultKeyClientIpCases')]
    public function testDefaultKeyLimitsIpv6ClientsByTheirNetwork(string $ip, string $expectedKey)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), Request::create('/login', 'GET', [], [], [], ['REMOTE_ADDR' => $ip])));

        $this->assertSame($expectedKey, $usedKey);
    }

    public static function provideDefaultKeyClientIpCases(): iterable
    {
        yield 'IPv4' => ['192.0.2.1', '192.0.2.1~/login'];
        yield 'IPv6' => ['2001:db8:1:2::1', '2001:db8:1:2::~/login'];
        yield 'IPv6 in the same /64' => ['2001:db8:1:2:ffff:ffff:ffff:ffff', '2001:db8:1:2::~/login'];
        yield 'IPv6 in another /64' => ['2001:db8:1:3::1', '2001:db8:1:3::~/login'];
        yield 'IPv4-mapped IPv6' => ['::ffff:192.0.2.1', '::ffff:192.0.2.1~/login'];
        yield 'not an IP' => ['unix:', 'unix:~/login'];
    }

    public function testExpressionKey()
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.2.3.4');

        $listener->onKernelControllerAttribute($this->makeEvent(
            new RateLimit('api', key: new Expression('request.getClientIp()')),
            $request,
            new ExpressionLanguage(),
        ));

        $this->assertSame('1.2.3.4', $usedKey);
    }

    public function testClosureKey()
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $listener->onKernelControllerAttribute($this->makeEvent(
            new RateLimit('api', key: static fn ($args, Request $request) => $request->getClientIp()),
            Request::create('/', server: ['REMOTE_ADDR' => '5.6.7.8']),
        ));

        $this->assertSame('5.6.7.8', $usedKey);
    }

    public function testNonStringKeyThrows()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must evaluate to a string, "int" given');

        $this->makeListener()->onKernelControllerAttribute($this->makeEvent(
            new RateLimit('api', key: static fn () => 42),
            Request::create('/'),
        ));
    }

    public function testNonStringKeyErrorNamesTheExtendingAttribute()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageIs('The value of the "$key" option of the "Symfony\\Component\\HttpKernel\\Tests\\EventListener\\RateLimitExposingHeaders" attribute must evaluate to a string, "int" given.');

        $this->makeListener()->onKernelControllerAttribute($this->makeEvent(
            new RateLimitExposingHeaders('api', static fn () => 42),
            Request::create('/'),
        ));
    }

    #[DataProvider('provideKeysWithPlaceholders')]
    public function testKeyPlaceholdersAreReplacedByRequestAttributes(string $key, string $expectedKey)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/');
        $request->attributes->add([
            'conference' => 'symfonycon',
            'year' => 2026,
            'city' => new class implements \Stringable {
                public function __toString(): string
                {
                    return 'amsterdam';
                }
            },
        ]);

        $listener->onKernelControllerAttribute($this->makeControllerEvent(new RateLimit('api', key: $key), $request));

        $this->assertSame($expectedKey, $usedKey);
    }

    public static function provideKeysWithPlaceholders(): iterable
    {
        yield 'string attribute' => ['ticket-sale-{conference}', 'ticket-sale-symfonycon'];
        yield 'integer attribute' => ['ticket-sale-{year}', 'ticket-sale-2026'];
        yield 'stringable attribute' => ['ticket-sale-{city}', 'ticket-sale-amsterdam'];
        yield 'several placeholders' => ['{conference}-{year}', 'symfonycon-2026'];
        yield 'braces around no name' => ['ticket-sale-{}-{ conference }-{conference', 'ticket-sale-{}-{ conference }-{conference'];
    }

    public function testKeyPlaceholdersAreCastLikeTheControllerArgument()
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/');
        $request->attributes->set('id', '07');
        $event = new ControllerAttributeEvent(new RateLimit('api', key: 'user-{id}'), new ControllerEvent($this->createStub(HttpKernelInterface::class), static fn (int $id) => null, $request, null));

        $listener->onKernelControllerAttribute($event);

        $this->assertSame('user-7', $usedKey);
    }

    public function testMissingRequestAttributeThrows()
    {
        $event = new ControllerAttributeEvent(new RateLimit('api', key: 'ticket-sale-{conference}'), new ControllerEvent($this->createStub(HttpKernelInterface::class), new RateLimitedController(), Request::create('/'), null));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIs('Cannot resolve the "{conference}" placeholder in the key of the "#[RateLimit]" attribute of "Symfony\\Component\\HttpKernel\\Tests\\EventListener\\RateLimitedController::__invoke()": the request has no "conference" attribute.');

        $this->makeListener()->onKernelControllerAttribute($event);
    }

    #[DataProvider('provideInvalidRequestAttributes')]
    public function testInvalidRequestAttributeThrows(mixed $value, string $type)
    {
        $request = Request::create('/');
        $request->attributes->set('conference', $value);
        $event = new ControllerAttributeEvent(new RateLimit('api', key: 'ticket-sale-{conference}'), new ControllerEvent($this->createStub(HttpKernelInterface::class), new RateLimitedController(), $request, null));

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageIs(\sprintf('Cannot resolve the "{conference}" placeholder in the key of the "#[RateLimit]" attribute of "Symfony\\Component\\HttpKernel\\Tests\\EventListener\\RateLimitedController::__invoke()": the "conference" request attribute must be a string, an integer or a "Stringable" object, "%s" given.', $type));

        $this->makeListener()->onKernelControllerAttribute($event);
    }

    public static function provideInvalidRequestAttributes(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'array' => [['slug' => 'symfonycon'], 'array'];
    }

    public function testRejectedDispatchesRateLimitExceededEvent()
    {
        if (!class_exists(RateLimitExceededEvent::class)) {
            $this->markTestSkipped('The installed "symfony/rate-limiter" does not provide RateLimitExceededEvent.');
        }

        $result = new RateLimitResult(0, new \DateTimeImmutable('+1 minute'), false, 5);

        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn($result);

        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($limiter);

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        $dispatcher = new EventDispatcher();
        $dispatchedEvent = null;
        $dispatcher->addListener(RateLimitExceededEvent::class, static function (RateLimitExceededEvent $event) use (&$dispatchedEvent) {
            $dispatchedEvent = $event;
        });

        $listener = new RateLimitAttributeListener($locator);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '9.9.9.9']);

        try {
            $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), $request), null, $dispatcher);
            $this->fail('Expected TooManyRequestsHttpException');
        } catch (TooManyRequestsHttpException) {
        }

        $this->assertInstanceOf(RateLimitExceededEvent::class, $dispatchedEvent);
        $this->assertSame($result, $dispatchedEvent->getRateLimit());
        $this->assertSame('api', $dispatchedEvent->getLimiterName());
        $this->assertSame('9.9.9.9~/', $dispatchedEvent->getKey());
    }

    public function testAcceptedDoesNotDispatchEvent()
    {
        $dispatched = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(RateLimitExceededEvent::class, static function ($event) use (&$dispatched) {
            $dispatched[] = $event;
        });

        $result = new RateLimitResult(4, new \DateTimeImmutable('now'), true, 5, new \DateTimeImmutable('+1 minute'));

        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn($result);

        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($limiter);

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        $listener = new RateLimitAttributeListener($locator);
        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api'), Request::create('/')), null, $dispatcher);

        $this->assertSame([], $dispatched);
    }

    #[DataProvider('provideKeysNotReadingArguments')]
    public function testKeyNotReadingArgumentsIsConsumedBeforeTheArgumentsAreResolved(string|Expression|null $key, string $expectedKey)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);
        $request->attributes->set('id', '42');
        $attribute = new RateLimit('api', key: $key);

        $listener->onKernelControllerAttribute($this->makeControllerEvent($attribute, $request, new ExpressionLanguage()));
        $this->assertSame($expectedKey, $usedKey);

        $usedKey = null;
        $listener->onKernelControllerAttribute($this->makeEvent($attribute, $request, new ExpressionLanguage()));
        $this->assertNull($usedKey);
    }

    public static function provideKeysNotReadingArguments(): iterable
    {
        yield 'default key' => [null, '1.2.3.4~/'];
        yield 'literal key' => ['shared', 'shared'];
        yield 'key with placeholders' => ['user-{id}', 'user-42'];
        yield 'expression not reading args' => [new Expression('request.getClientIp()'), '1.2.3.4'];
    }

    #[DataProvider('provideKeysReadingArguments')]
    public function testKeyReadingArgumentsIsConsumedOnceTheArgumentsAreResolved(Expression|\Closure $key)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/');
        $attribute = new RateLimit('api', key: $key);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $controller = static fn ($id) => null;

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, new ControllerEvent($kernel, $controller, $request, null), new ExpressionLanguage()));
        $this->assertNull($usedKey);

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, new ControllerArgumentsEvent($kernel, $controller, ['42'], $request, null), new ExpressionLanguage()));
        $this->assertSame('user-42', $usedKey);
    }

    public static function provideKeysReadingArguments(): iterable
    {
        yield 'expression reading args' => [new Expression('"user-" ~ args["id"]')];
        yield 'closure' => [static fn (array $args) => 'user-'.$args['id']];
    }

    public function testExpressionKeyIsLintedByTheExpressionLanguageThatEvaluatesIt()
    {
        $expressionLanguage = new class extends ExpressionLanguage {
            public array $lintedNames = [];

            public function lint(Expression|string $expression, ?array $names, int $flags = 0): void
            {
                $this->lintedNames[] = $names;

                parent::lint($expression, $names, $flags);
            }
        };

        $listener = new RateLimitAttributeListener($this->createStub(ServiceProviderInterface::class), $expressionLanguage);
        $listener->onKernelControllerAttribute($this->makeControllerEvent(new RateLimit('api', key: new Expression('"user-" ~ args["id"]')), Request::create('/'), $expressionLanguage));

        $this->assertSame([['request', 'this']], $expressionLanguage->lintedNames);
    }

    public function testRejectionThroughARealKernelHappensBeforeTheArgumentsAreResolved()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER => [RateLimit::class => true],
            KernelEvents::CONTROLLER_ARGUMENTS => [RateLimit::class => true],
        ]));
        $dispatcher->addSubscriber($this->makeListener(false));

        $valueResolver = new class implements ValueResolverInterface {
            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                throw new \LogicException('The arguments of a rejected request must not be resolved.');
            }
        };
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver(null, [$valueResolver]));

        $request = Request::create('/');
        $request->attributes->set('_controller', new RateLimitedControllerWithArgument());

        $this->expectException(TooManyRequestsHttpException::class);

        $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    }

    public function testMethodFilterSkipsNonMatchingMethod()
    {
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        $factory->expects($this->never())->method('create');

        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($factory);
        $locator->method('getProvidedServices')->willReturn(['api' => RateLimiterFactoryInterface::class]);

        $listener = new RateLimitAttributeListener($locator);
        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('api', methods: ['POST']), Request::create('/', 'GET')));
    }

    public static function provideIfConditions(): iterable
    {
        yield 'false' => [false, null];
        yield 'true' => [true, '1.2.3.4~/'];
        yield 'closure evaluating to false' => [static fn ($args, Request $request) => $request->isMethod('POST'), null];
        yield 'closure evaluating to true' => [static fn ($args, Request $request) => $request->isMethod('GET'), '1.2.3.4~/'];
        yield 'expression evaluating to false' => [new Expression('request.isMethod("POST")'), null];
        yield 'expression evaluating to true' => [new Expression('request.isMethod("GET")'), '1.2.3.4~/'];
    }

    #[DataProvider('provideIfConditions')]
    public function testIf(bool|Expression|\Closure $if, ?string $expectedKey)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);

        $listener->onKernelControllerAttribute($this->makeEvent(
            new RateLimit('api', if: $if),
            Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']),
            new ExpressionLanguage(),
        ));

        $this->assertSame($expectedKey, $usedKey);
    }

    public function testFalseIfIsEvaluatedBeforeTheLimiterIsLookedUp()
    {
        $locator = $this->createStub(ServiceProviderInterface::class);
        $locator->method('has')->willReturn(false);
        $locator->method('getProvidedServices')->willReturn([]);

        $listener = new RateLimitAttributeListener($locator);
        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit('missing', if: static fn () => false), Request::create('/')));

        $this->addToAssertionCount(1);
    }

    public function testFalseIfIsEvaluatedBeforeTheKey()
    {
        $this->makeListener()->onKernelControllerAttribute($this->makeEvent(
            new RateLimit('api', key: static fn () => throw new \LogicException('The key must not be evaluated.'), if: static fn () => false),
            Request::create('/'),
        ));

        $this->addToAssertionCount(1);
    }

    public function testNonBooleanIfThrows()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must evaluate to a boolean, "int" given');

        $this->makeListener()->onKernelControllerAttribute($this->makeEvent(
            new RateLimit('api', if: static fn () => 42),
            Request::create('/'),
        ));
    }

    public function testNonBooleanIfErrorNamesTheExtendingAttribute()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageIs('The value of the "$if" option of the "Symfony\\Component\\HttpKernel\\Tests\\EventListener\\RateLimitExposingHeaders" attribute must evaluate to a boolean, "int" given.');

        $this->makeListener()->onKernelControllerAttribute($this->makeEvent(
            new RateLimitExposingHeaders('api', null, static fn () => 42),
            Request::create('/'),
        ));
    }

    #[DataProvider('provideConditionsReadingArguments')]
    public function testConditionReadingArgumentsIsConsumedOnceTheArgumentsAreResolved(Expression|\Closure $if)
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
        $attribute = new RateLimit('api', if: $if);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $controller = static fn ($id) => null;

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, new ControllerEvent($kernel, $controller, $request, null), new ExpressionLanguage()));
        $this->assertNull($usedKey, 'the condition reads the arguments, so it cannot be answered yet');

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, new ControllerArgumentsEvent($kernel, $controller, ['42'], $request, null), new ExpressionLanguage()));
        $this->assertSame('1.2.3.4~/', $usedKey);
    }

    public static function provideConditionsReadingArguments(): iterable
    {
        yield 'expression reading args' => [new Expression('args["id"] != "0"')];
        yield 'closure' => [static fn (array $args) => '0' !== $args['id']];
    }

    public function testConditionNotReadingArgumentsIsConsumedBeforeTheArgumentsAreResolved()
    {
        $listener = $this->makeListenerCapturingKey($usedKey);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
        $attribute = new RateLimit('api', if: new Expression('request.isMethod("GET")'));

        $listener->onKernelControllerAttribute($this->makeControllerEvent($attribute, $request, new ExpressionLanguage()));
        $this->assertSame('1.2.3.4~/', $usedKey);

        $usedKey = null;
        $listener->onKernelControllerAttribute($this->makeEvent($attribute, $request, new ExpressionLanguage()));
        $this->assertNull($usedKey, 'the limit is not consumed a second time');
    }

    public function testStackedConditionalLimitersThroughARealKernelOnlyConsumeTheMatchingOne()
    {
        $kernel = $this->makeRealKernelWithLimiters([
            'anonymous' => ['policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 minute'],
            'authenticated' => ['policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 minute'],
        ]);

        $handle = static function (bool $authenticated) use ($kernel): Response {
            $request = Request::create('/', server: ['REMOTE_ADDR' => '1.2.3.4']);
            $request->attributes->set('_controller', new ConditionallyRateLimitedController());

            if ($authenticated) {
                $request->headers->set('Authorization', 'Bearer token');
            }

            return $kernel->handle($request);
        };

        $anonymous = $handle(false);
        $this->assertSame('2', $anonymous->headers->get('X-RateLimit-Limit'));
        $this->assertSame('1', $anonymous->headers->get('X-RateLimit-Remaining'));

        $authenticated = $handle(true);
        $this->assertSame('100', $authenticated->headers->get('X-RateLimit-Limit'), 'the other limiter speaks for this request');
        $this->assertSame('99', $authenticated->headers->get('X-RateLimit-Remaining'));

        $anonymousAgain = $handle(false);
        $this->assertSame('2', $anonymousAgain->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $anonymousAgain->headers->get('X-RateLimit-Remaining'));
    }

    public static function providePolicyControllers(): iterable
    {
        yield 'fixed_window' => [new FixedWindowPolicyController()];
        yield 'sliding_window' => [new SlidingWindowPolicyController()];
        yield 'token_bucket' => [new TokenBucketPolicyController()];
    }

    #[DataProvider('providePolicyControllers')]
    public function testPolicyThroughARealKernel(object $controller)
    {
        $kernel = $this->makePolicyKernel();

        foreach ([1, 0] as $remaining) {
            $response = $this->handleThrough($kernel, $controller);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('2', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) $remaining, $response->headers->get('X-RateLimit-Remaining'));
        }

        $this->assertSame(429, $this->handleThrough($kernel, $controller)->getStatusCode());
    }

    public function testPoliciesOfDifferentControllersDoNotShareABucket()
    {
        $kernel = $this->makePolicyKernel();

        $this->handleThrough($kernel, new FixedWindowPolicyController());
        $this->handleThrough($kernel, new FixedWindowPolicyController());
        $this->assertSame(429, $this->handleThrough($kernel, new FixedWindowPolicyController())->getStatusCode());

        $this->assertSame(200, $this->handleThrough($kernel, new OtherFixedWindowPolicyController())->getStatusCode());
    }

    public function testPoliciesOfControllersInheritingTheSameActionDoNotShareABucket()
    {
        $kernel = $this->makePolicyKernel();
        $statusCodes = [];

        foreach ([FirstPolicyActionController::class, FirstPolicyActionController::class, SecondPolicyActionController::class] as $class) {
            $request = Request::create('/');
            $request->attributes->set('_controller', [new $class(), 'action']);
            $statusCodes[] = $kernel->handle($request)->getStatusCode();
        }

        $this->assertSame([200, 429, 200], $statusCodes);
    }

    public function testStackedPoliciesDoNotShareABucket()
    {
        $kernel = $this->makePolicyKernel();

        foreach ([1, 0] as $remaining) {
            $response = $this->handleThrough($kernel, new StackedPolicyController());

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('2', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) $remaining, $response->headers->get('X-RateLimit-Remaining'));
        }

        $this->assertSame(429, $this->handleThrough($kernel, new StackedPolicyController())->getStatusCode());
    }

    public function testStackedIdenticalPoliciesDoNotShareABucket()
    {
        $kernel = $this->makePolicyKernel();

        $this->assertSame(200, $this->handleThrough($kernel, new StackedIdenticalPolicyController())->getStatusCode());
        $this->assertSame(200, $this->handleThrough($kernel, new StackedIdenticalPolicyController())->getStatusCode());
        $this->assertSame(429, $this->handleThrough($kernel, new StackedIdenticalPolicyController())->getStatusCode());
    }

    public function testRejectedPolicyDispatchesRateLimitExceededEventNamedAfterTheController()
    {
        $limiterNames = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(RateLimitExceededEvent::class, static function (RateLimitExceededEvent $event) use (&$limiterNames) {
            $limiterNames[] = $event->getLimiterName();
        });
        $kernel = $this->makePolicyKernel($dispatcher);

        foreach (range(1, 3) as $i) {
            $this->handleThrough($kernel, new FixedWindowPolicyController());
        }

        $this->assertCount(1, $limiterNames);
        $this->assertSame(FixedWindowPolicyController::class.'::__invoke#0', $limiterNames[0]);
    }

    public function testPolicyRequiresTheBuilder()
    {
        $listener = new RateLimitAttributeListener($this->createStub(ServiceProviderInterface::class));

        $this->expectException(\LogicException::class);
        $listener->onKernelControllerAttribute($this->makeEvent(new RateLimit(new FixedWindowPolicy(1, '1 minute')), Request::create('/')));
    }

    private function makePolicyKernel(?EventDispatcher $dispatcher = null): HttpKernel
    {
        $dispatcher ??= new EventDispatcher();
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER_ARGUMENTS => [RateLimit::class => true],
        ]));
        $dispatcher->addSubscriber(new RateLimitAttributeListener($this->createStub(ServiceProviderInterface::class), null, new RateLimiterBuilder(new InMemoryStorage())));
        $dispatcher->addSubscriber(new ErrorListener(static fn () => new Response('error')));

        return new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());
    }
}

class RateLimitedController
{
    #[RateLimit('api', exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

#[\Attribute(\Attribute::TARGET_METHOD)]
class RateLimitExposingHeaders extends RateLimit
{
    public function __construct(string $limiter, string|Expression|\Closure|null $key = null, bool|Expression|\Closure $if = true)
    {
        parent::__construct($limiter, $key, 1, [], true, $if);
    }
}

class ExtendedRateLimitController
{
    #[RateLimitExposingHeaders('api')]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class RateLimitedControllerWithArgument
{
    #[RateLimit('api')]
    public function __invoke(string $id): Response
    {
        return new Response($id);
    }
}

class CachedRateLimitedController
{
    #[Cache(smaxage: 3600)]
    #[RateLimit('api', exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class PubliclyCacheableRateLimitedController
{
    #[RateLimit('api', key: 'shared', exposeHeaders: true)]
    public function __invoke(): Response
    {
        $response = new Response('ok');
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}

class TokenCostRateLimitController
{
    #[RateLimit('api', tokens: 3, exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class BareRateLimitController
{
    #[RateLimit('api')]
    public function __invoke(): Response
    {
        $response = new Response('ok');
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}

class StackedRateLimitController
{
    #[RateLimit('generous', key: 'k', exposeHeaders: true)]
    #[RateLimit('tight', key: 'k', exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class StackedRejectingOptedOutController
{
    #[RateLimit('generous', key: 'k', exposeHeaders: true)]
    #[RateLimit('tight', key: 'k', exposeHeaders: false)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class StackedTokenCostController
{
    #[RateLimit('cheap', key: 'k', exposeHeaders: true)]
    #[RateLimit('pricey', key: 'k', tokens: 10, exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class ConditionallyRateLimitedController
{
    #[RateLimit('anonymous', key: 'k', exposeHeaders: true, if: new Expression('!request.headers.has("Authorization")'))]
    #[RateLimit('authenticated', key: 'k', exposeHeaders: true, if: new Expression('request.headers.has("Authorization")'))]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class RateLimitedControllerReceivingTheRejection
{
    #[RateLimit('api', exposeHeaders: true)]
    public function __invoke(?RateLimitExceededException $exception = null): Response
    {
        return new Response($exception ? 'limited for '.$exception->getRateLimit()->getRetryAfter()->getTimestamp() : 'ok');
    }
}

class FixedWindowPolicyController
{
    #[RateLimit(new FixedWindowPolicy(2, '1 minute'), exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class OtherFixedWindowPolicyController
{
    #[RateLimit(new FixedWindowPolicy(2, '1 minute'), exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class SlidingWindowPolicyController
{
    #[RateLimit(new SlidingWindowPolicy(2, '1 minute'), exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class TokenBucketPolicyController
{
    #[RateLimit(new TokenBucketPolicy(2, '1 minute'), exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class StackedPolicyController
{
    #[RateLimit(new SlidingWindowPolicy(2, '1 minute'), key: 'k', exposeHeaders: true)]
    #[RateLimit(new SlidingWindowPolicy(5, '1 minute'), key: 'k', exposeHeaders: true)]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

class StackedIdenticalPolicyController
{
    #[RateLimit(new FixedWindowPolicy(2, '1 minute'), key: 'k')]
    #[RateLimit(new FixedWindowPolicy(2, '1 minute'), key: 'k')]
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}

abstract class PolicyActionController
{
    public function action(): Response
    {
        return new Response('ok');
    }
}

#[RateLimit(new FixedWindowPolicy(1, '1 minute'), key: 'k')]
class FirstPolicyActionController extends PolicyActionController
{
}

#[RateLimit(new FixedWindowPolicy(1, '1 minute'), key: 'k')]
class SecondPolicyActionController extends PolicyActionController
{
}
