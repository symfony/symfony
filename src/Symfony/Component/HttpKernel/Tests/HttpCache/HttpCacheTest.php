<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\HttpCache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpCache\Esi;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\Ssi;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;

#[Group('time-sensitive')]
class HttpCacheTest extends HttpCacheTestCase
{
    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildShutdownDoesNotReleaseTheParentStoreLocks()
    {
        $store = $this->createStore();
        $this->cache = new HttpCache($this->createStub(HttpKernelInterface::class), $store);
        $request = Request::create('/locked');
        $observer = $this->createStore();

        $this->assertTrue($store->lock($request));
        $this->assertTrue($observer->isLocked($request));

        if (0 === $pid = pcntl_fork()) {
            exit(0);
        }

        $this->assertGreaterThan(0, $pid);
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertTrue($observer->isLocked($request));
        $this->assertTrue($store->unlock($request));
        $this->assertFalse($observer->isLocked($request));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildCanUseTheInheritedStoreInANewHttpCache()
    {
        $store = $this->createStore();
        $this->cache = new HttpCache($this->createStub(HttpKernelInterface::class), $store);
        $request = Request::create('/parent');
        $childRequest = Request::create('/child');
        $observer = $this->createStore();

        $this->assertTrue($store->lock($request));

        if (0 === $pid = pcntl_fork()) {
            new HttpCache($this->createStub(HttpKernelInterface::class), $store);
            exit(true === $store->lock($childRequest) ? 0 : 1);
        }

        $this->assertGreaterThan(0, $pid);
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertTrue($observer->isLocked($request));
        $this->assertFalse($observer->isLocked($childRequest));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildShutdownDoesNotCleanUpACustomStore()
    {
        $cleanup = tmpfile();
        $store = $this->createStub(StoreInterface::class);
        $store->method('cleanup')->willReturnCallback(static function () use ($cleanup) {
            if (\is_resource($cleanup)) {
                fwrite($cleanup, 'cleanup');
            }
        });
        new HttpCache($this->createStub(HttpKernelInterface::class), $store);

        if (0 === $pid = pcntl_fork()) {
            exit(0);
        }

        $this->assertGreaterThan(0, $pid);
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        rewind($cleanup);
        $this->assertSame('', stream_get_contents($cleanup));
        fclose($cleanup);
    }

    public function testTerminateDelegatesTerminationOnlyForTerminableInterface()
    {
        $storeMock = $this->createStub(StoreInterface::class);

        // does not implement TerminableInterface
        $kernel = new TestKernel();
        $httpCache = new HttpCache($kernel, $storeMock);
        $httpCache->terminate(Request::create('/'), new Response());

        $this->assertFalse($kernel->terminateCalled, 'terminate() is never called if the kernel class does not implement TerminableInterface');

        // implements TerminableInterface
        $kernelMock = $this->getMockBuilder(Kernel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['terminate', 'registerBundles', 'registerContainerConfiguration'])
            ->getMock();

        $kernelMock->expects($this->once())
            ->method('terminate');

        $kernel = new HttpCache($kernelMock, $storeMock);
        $kernel->terminate(Request::create('/'), new Response());
    }

    public function testDoesNotCallTerminateOnFreshResponse()
    {
        $terminateEvents = [];

        $eventDispatcher = $this->createMock(EventDispatcher::class);
        $eventDispatcher
            ->expects($this->atLeastOnce())
            ->method('dispatch')
            ->with($this->callback(static function ($event) use (&$terminateEvents) {
                if ($event instanceof TerminateEvent) {
                    $terminateEvents[] = $event;
                }

                return true;
            }));

        $this->setNextResponse(
            200,
            [
                'ETag' => '1234',
                'Cache-Control' => 'public, s-maxage=60',
            ],
            'Hello World',
            null,
            $eventDispatcher
        );

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->cache->terminate($this->request, $this->response);

        sleep(2);

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertEquals(2, $this->response->headers->get('Age'));
        $this->cache->terminate($this->request, $this->response);

        $this->assertCount(1, $terminateEvents);
    }

    #[DataProvider('provideTerminateBackendRequestCases')]
    public function testTerminateUsesBackendRequestOnCacheMiss(string $method, string $expectedMethod)
    {
        $terminateEvents = [];

        $eventDispatcher = $this->createStub(EventDispatcher::class);
        $eventDispatcher
            ->method('dispatch')
            ->willReturnCallback(static function ($event) use (&$terminateEvents) {
                if ($event instanceof TerminateEvent) {
                    $terminateEvents[] = $event;
                }

                return $event;
            });

        $this->setNextResponse(
            200,
            ['Cache-Control' => 'public, s-maxage=60'],
            'Hello World',
            static function (Request $request): void {
                $request->attributes->set('terminate_attribute', 'present');
            },
            $eventDispatcher
        );

        $this->request($method, '/');
        $this->cache->terminate($this->request, $this->response);

        $this->assertCount(1, $terminateEvents);
        $this->assertSame($expectedMethod, $terminateEvents[0]->getRequest()->getMethod());
        $this->assertSame('present', $terminateEvents[0]->getRequest()->attributes->get('terminate_attribute'));
    }

    public static function provideTerminateBackendRequestCases(): iterable
    {
        yield 'GET is forwarded as-is' => ['GET', 'GET'];
        // HEAD requests are forwarded to the backend as GET sub-requests
        yield 'HEAD is forwarded as GET' => ['HEAD', 'GET'];
    }

    public function testPassesOnNonGetHeadRequests()
    {
        $this->setNextResponse(200);
        $this->request('POST', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertResponseOk();
        $this->assertTraceContains('pass');
        $this->assertFalse($this->response->headers->has('Age'));
    }

    public function testPassesSuspiciousMethodRequests()
    {
        $this->setNextResponse(200);
        $this->request('POST', '/', ['HTTP_X-HTTP-Method-Override' => '__CONSTRUCT']);
        $this->assertHttpKernelIsCalled();
        $this->assertResponseOk();
        $this->assertTraceNotContains('stale');
        $this->assertTraceNotContains('invalid');
        $this->assertFalse($this->response->headers->has('Age'));
    }

    public function testInvalidatesOnPostPutDeleteRequests()
    {
        foreach (['post', 'put', 'delete'] as $method) {
            $this->setNextResponse(200);
            $this->request($method, '/');

            $this->assertHttpKernelIsCalled();
            $this->assertResponseOk();
            $this->assertTraceContains('invalidate');
            $this->assertTraceContains('pass');
        }
    }

    public function testDoesNotCacheWithAuthorizationRequestHeaderAndNonPublicResponse()
    {
        $this->setNextResponse(200, ['ETag' => '"Foo"']);
        $this->request('GET', '/', ['HTTP_AUTHORIZATION' => 'basic foobarbaz']);

        $this->assertHttpKernelIsCalled();
        $this->assertResponseOk();
        $this->assertEquals('private', $this->response->headers->get('Cache-Control'));

        $this->assertTraceContains('miss');
        $this->assertTraceNotContains('store');
        $this->assertFalse($this->response->headers->has('Age'));
    }

    public function testDoesCacheWithAuthorizationRequestHeaderAndPublicResponse()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'ETag' => '"Foo"']);
        $this->request('GET', '/', ['HTTP_AUTHORIZATION' => 'basic foobarbaz']);

        $this->assertHttpKernelIsCalled();
        $this->assertResponseOk();
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertTrue($this->response->headers->has('Age'));
        $this->assertEquals('public', $this->response->headers->get('Cache-Control'));
    }

    public function testDoesNotCacheWithCookieHeaderAndNonPublicResponse()
    {
        $this->setNextResponse(200, ['ETag' => '"Foo"']);
        $this->request('GET', '/', [], ['foo' => 'bar']);

        $this->assertHttpKernelIsCalled();
        $this->assertResponseOk();
        $this->assertEquals('private', $this->response->headers->get('Cache-Control'));
        $this->assertTraceContains('miss');
        $this->assertTraceNotContains('store');
        $this->assertFalse($this->response->headers->has('Age'));
    }

    public function testDoesNotCacheRequestsWithACookieHeader()
    {
        $this->setNextResponse(200);
        $this->request('GET', '/', [], ['foo' => 'bar']);

        $this->assertHttpKernelIsCalled();
        $this->assertResponseOk();
        $this->assertEquals('private', $this->response->headers->get('Cache-Control'));
        $this->assertTraceContains('miss');
        $this->assertTraceNotContains('store');
        $this->assertFalse($this->response->headers->has('Age'));
    }

    public function testRespondsWith304WhenIfModifiedSinceMatchesLastModified()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());

        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Last-Modified' => $time->format(\DATE_RFC2822), 'Content-Type' => 'text/plain'], 'Hello World');
        $this->request('GET', '/', ['HTTP_IF_MODIFIED_SINCE' => $time->format(\DATE_RFC2822)]);

        $this->assertHttpKernelIsCalled();
        $this->assertEquals(304, $this->response->getStatusCode());
        $this->assertEquals('', $this->response->headers->get('Content-Type'));
        $this->assertSame('', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
    }

    public function testRespondsWith304WhenIfNoneMatchMatchesETag()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'ETag' => '12345', 'Content-Type' => 'text/plain'], 'Hello World');
        $this->request('GET', '/', ['HTTP_IF_NONE_MATCH' => '12345']);

        $this->assertHttpKernelIsCalled();
        $this->assertEquals(304, $this->response->getStatusCode());
        $this->assertEquals('', $this->response->headers->get('Content-Type'));
        $this->assertTrue($this->response->headers->has('ETag'));
        $this->assertSame('', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
    }

    public function testRespondsWith304WhenIfNoneMatchAndIfModifiedSinceBothMatch()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());

        $this->setNextResponse(200, [], '', static function ($request, $response) use ($time) {
            $response->setStatusCode(200);
            $response->headers->set('ETag', '12345');
            $response->headers->set('Last-Modified', $time->format(\DATE_RFC2822));
            $response->headers->set('Content-Type', 'text/plain');
            $response->setContent('Hello World');
        });

        // only ETag matches
        $t = \DateTimeImmutable::createFromTimestamp(time() - 3600);
        $this->request('GET', '/', ['HTTP_IF_NONE_MATCH' => '12345', 'HTTP_IF_MODIFIED_SINCE' => $t->format(\DATE_RFC2822)]);
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(304, $this->response->getStatusCode());

        // only Last-Modified matches
        $this->request('GET', '/', ['HTTP_IF_NONE_MATCH' => '1234', 'HTTP_IF_MODIFIED_SINCE' => $time->format(\DATE_RFC2822)]);
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());

        // Both matches
        $this->request('GET', '/', ['HTTP_IF_NONE_MATCH' => '12345', 'HTTP_IF_MODIFIED_SINCE' => $time->format(\DATE_RFC2822)]);
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(304, $this->response->getStatusCode());
    }

    public function testIncrementsMaxAgeWhenNoDateIsSpecifiedEventWhenUsingETag()
    {
        $this->setNextResponse(
            200,
            [
                'ETag' => '1234',
                'Cache-Control' => 'public, s-maxage=60',
            ]
        );

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        sleep(2);

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertEquals(2, $this->response->headers->get('Age'));
    }

    public function testValidatesPrivateResponsesCachedOnTheClient()
    {
        $this->setNextResponse(200, [], '', static function (Request $request, $response) {
            $etags = preg_split('/\s*,\s*/', $request->headers->get('IF_NONE_MATCH', ''));
            if ($request->cookies->has('authenticated')) {
                $response->headers->set('Cache-Control', 'private, no-store');
                $response->setETag('"private tag"');
                if (\in_array('"private tag"', $etags, true)) {
                    $response->setStatusCode(304);
                } else {
                    $response->setStatusCode(200);
                    $response->headers->set('Content-Type', 'text/plain');
                    $response->setContent('private data');
                }
            } else {
                $response->headers->set('Cache-Control', 'public');
                $response->setETag('"public tag"');
                if (\in_array('"public tag"', $etags, true)) {
                    $response->setStatusCode(304);
                } else {
                    $response->setStatusCode(200);
                    $response->headers->set('Content-Type', 'text/plain');
                    $response->setContent('public data');
                }
            }
        });

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('"public tag"', $this->response->headers->get('ETag'));
        $this->assertEquals('public data', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        $this->request('GET', '/', [], ['authenticated' => '']);
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('"private tag"', $this->response->headers->get('ETag'));
        $this->assertEquals('private data', $this->response->getContent());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('invalid');
        $this->assertTraceNotContains('store');
    }

    public function testStoresResponsesWhenNoCacheRequestDirectivePresent()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() + 5);

        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Expires' => $time->format(\DATE_RFC2822)]);
        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'no-cache']);

        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('store');
        $this->assertTrue($this->response->headers->has('Age'));
    }

    public function testReloadsResponsesWhenCacheHitsButNoCacheRequestDirectivePresentWhenAllowReloadIsSetTrue()
    {
        $count = 0;

        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10000'], '', static function ($request, $response) use (&$count) {
            ++$count;
            $response->setContent(1 == $count ? 'Hello World' : 'Goodbye World');
        });

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('store');

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('fresh');

        $this->cacheConfig['allow_reload'] = true;
        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'no-cache']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Goodbye World', $this->response->getContent());
        $this->assertTraceContains('reload');
        $this->assertTraceContains('store');
    }

    public function testDoesNotReloadResponsesWhenAllowReloadIsSetFalseDefault()
    {
        $count = 0;

        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10000'], '', static function ($request, $response) use (&$count) {
            ++$count;
            $response->setContent(1 == $count ? 'Hello World' : 'Goodbye World');
        });

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('store');

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('fresh');

        $this->cacheConfig['allow_reload'] = false;
        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'no-cache']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceNotContains('reload');

        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'no-cache']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceNotContains('reload');
    }

    public function testRevalidatesFreshCacheEntryWhenMaxAgeRequestDirectiveIsExceededWhenAllowRevalidateOptionIsSetTrue()
    {
        $count = 0;

        $this->setNextResponse(200, [], '', static function ($request, $response) use (&$count) {
            ++$count;
            $response->headers->set('Cache-Control', 'public, max-age=10000');
            $response->setETag($count);
            $response->setContent(1 == $count ? 'Hello World' : 'Goodbye World');
        });

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('store');

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('fresh');

        $this->cacheConfig['allow_revalidate'] = true;
        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'max-age=0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Goodbye World', $this->response->getContent());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('invalid');
        $this->assertTraceContains('store');
    }

    public function testDoesNotRevalidateFreshCacheEntryWhenEnableRevalidateOptionIsSetFalseDefault()
    {
        $count = 0;

        $this->setNextResponse(200, [], '', static function ($request, $response) use (&$count) {
            ++$count;
            $response->headers->set('Cache-Control', 'public, max-age=10000');
            $response->setETag($count);
            $response->setContent(1 == $count ? 'Hello World' : 'Goodbye World');
        });

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('store');

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('fresh');

        $this->cacheConfig['allow_revalidate'] = false;
        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'max-age=0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceNotContains('stale');
        $this->assertTraceNotContains('invalid');
        $this->assertTraceContains('fresh');

        $this->request('GET', '/', ['HTTP_CACHE_CONTROL' => 'max-age=0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceNotContains('stale');
        $this->assertTraceNotContains('invalid');
        $this->assertTraceContains('fresh');
    }

    public function testFetchesResponseFromBackendWhenCacheMisses()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() + 5);
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Expires' => $time->format(\DATE_RFC2822)]);

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');
        $this->assertTrue($this->response->headers->has('Age'));
    }

    public function testDoesNotCacheSomeStatusCodeResponses()
    {
        foreach (array_merge(range(201, 202), range(204, 206), range(303, 305), range(400, 403), range(405, 409), range(411, 417), range(500, 505)) as $code) {
            $time = \DateTimeImmutable::createFromTimestamp(time() + 5);
            $this->setNextResponse($code, ['Expires' => $time->format(\DATE_RFC2822)]);

            $this->request('GET', '/');
            $this->assertEquals($code, $this->response->getStatusCode());
            $this->assertTraceNotContains('store');
            $this->assertFalse($this->response->headers->has('Age'));
        }
    }

    public function testDoesNotCacheResponsesWithExplicitNoStoreDirective()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() + 5);
        $this->setNextResponse(200, ['Expires' => $time->format(\DATE_RFC2822), 'Cache-Control' => 'no-store']);

        $this->request('GET', '/');
        $this->assertTraceNotContains('store');
        $this->assertFalse($this->response->headers->has('Age'));
    }

    public function testDoesNotCacheResponsesWithoutFreshnessInformationOrAValidator()
    {
        $this->setNextResponse();

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceNotContains('store');
    }

    public function testDoesNotCacheBinaryFileResponses()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_binary_file_');
        file_put_contents($file, 'Hello World');

        $this->kernel = new class($file) extends TestHttpKernel {
            public function __construct(private string $file)
            {
                parent::__construct(null, 200, []);
            }

            public function callController(Request $request): Response
            {
                $this->called = true;

                return (new BinaryFileResponse($this->file, 200, ['Content-Type' => 'text/plain']))->setMaxAge(10);
            }
        };

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceNotContains('fresh');
        $this->assertInstanceOf(BinaryFileResponse::class, $this->response);

        ob_start();
        $this->response->sendContent();
        $this->assertSame('Hello World', ob_get_clean());

        unlink($file);
    }

    public function testDoesNotCacheStreamedResponses()
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->exactly(2))
            ->method('handle')
            ->willReturnCallback(static fn () => new StreamedResponse(static function () { echo 'Hello World'; }, 200, ['Cache-Control' => 'public, max-age=300']));

        $cache = new HttpCache($kernel, $this->createStore());

        $response = $cache->handle(Request::create('/'));
        $this->assertSame(['miss'], current($cache->getTraces()));
        $this->assertFalse($response->headers->has('Age'));

        $cache->handle(Request::create('/'));
        $this->assertSame(['miss'], current($cache->getTraces()));
    }

    public function testTracesStoreWhenTheStoreDigestsAResponseWithoutContent()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn(new StreamedResponse(static function () { echo 'Hello World'; }, 200, ['Cache-Control' => 'public, max-age=300']));

        $store = $this->createMock(StoreInterface::class);
        $store->expects($this->once())
            ->method('write')
            ->willReturnCallback(static function (Request $request, Response $response): string {
                $response->headers->set('X-Content-Digest', 'en-digest');

                return 'key';
            });

        $cache = new HttpCache($kernel, $store);
        $response = $cache->handle(Request::create('/'));

        $this->assertSame(['miss', 'store'], current($cache->getTraces()));
        $this->assertTrue($response->headers->has('Age'));
    }

    public function testCachesResponsesWithExplicitNoCacheDirective()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() + 5);
        $this->setNextResponse(200, ['Expires' => $time->format(\DATE_RFC2822), 'Cache-Control' => 'public, no-cache']);

        $this->request('GET', '/');
        $this->assertTraceContains('store');
        $this->assertTrue($this->response->headers->has('Age'));
    }

    public function testRevalidatesResponsesWithNoCacheDirectiveEvenIfFresh()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, no-cache, max-age=10', 'ETag' => 'some-etag'], 'OK');
        $this->request('GET', '/'); // warm the cache

        sleep(5);

        $this->setNextResponse(304, ['Cache-Control' => 'public, no-cache, max-age=10', 'ETag' => 'some-etag']);
        $this->request('GET', '/');

        $this->assertHttpKernelIsCalled(); // no-cache -> MUST have revalidated at origin
        $this->assertTraceContains('valid');
        $this->assertEquals('OK', $this->response->getContent());
        $this->assertEquals(0, $this->response->getAge());
    }

    public function testCachesResponsesWithAnExpirationHeader()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() + 5);
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Expires' => $time->format(\DATE_RFC2822)]);

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        $values = $this->getMetaStorageValues();
        $this->assertCount(1, $values);
    }

    public function testCachesResponsesWithAMaxAgeDirective()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=5']);

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        $values = $this->getMetaStorageValues();
        $this->assertCount(1, $values);
    }

    public function testCachesResponsesWithASMaxAgeDirective()
    {
        $this->setNextResponse(200, ['Cache-Control' => 's-maxage=5']);

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        $values = $this->getMetaStorageValues();
        $this->assertCount(1, $values);
    }

    public function testCachesResponsesWithALastModifiedValidatorButNoFreshnessInformation()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Last-Modified' => $time->format(\DATE_RFC2822)]);

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
    }

    public function testCachesResponsesWithAnETagValidatorButNoFreshnessInformation()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'ETag' => '"123456"']);

        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
    }

    public function testHitsCachedResponsesWithExpiresHeader()
    {
        $time1 = \DateTimeImmutable::createFromTimestamp(time() - 5);
        $time2 = \DateTimeImmutable::createFromTimestamp(time() + 5);
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Date' => $time1->format(\DATE_RFC2822), 'Expires' => $time2->format(\DATE_RFC2822)]);

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertLessThan(2, strtotime($this->responses[0]->headers->get('Date')) - strtotime($this->response->headers->get('Date')));
        $this->assertGreaterThan(0, $this->response->headers->get('Age'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
    }

    public function testHitsCachedResponseWithMaxAgeDirective()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() - 5);
        $this->setNextResponse(200, ['Date' => $time->format(\DATE_RFC2822), 'Cache-Control' => 'public, max-age=10']);

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertLessThan(2, strtotime($this->responses[0]->headers->get('Date')) - strtotime($this->response->headers->get('Date')));
        $this->assertGreaterThan(0, $this->response->headers->get('Age'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
    }

    public function testReleasesTheLockWhenTheRevalidatedResponseIsNotStored()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        // Last-Modified makes the response validateable, so it is stored although it is already stale
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=0, must-revalidate', 'Last-Modified' => 'some while ago'], 'Old response');
        $this->request('GET', '/');
        $this->assertTraceContains('store');

        $this->setNextResponse(200, ['Cache-Control' => 'private'], 'New response');
        $this->request('GET', '/');
        $this->assertTraceContains('invalid');
        $this->assertTraceNotContains('store');

        $this->assertFalse($this->store->isLocked(Request::create('/', 'GET')));
        $this->assertFalse($this->createStore()->isLocked(Request::create('/', 'GET')));
    }

    public function testReleasesTheLockWhenTheRevalidationThrows()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=0, must-revalidate', 'Last-Modified' => 'some while ago'], 'Old response');
        $this->request('GET', '/');
        $this->assertTraceContains('store');

        $this->setNextResponse(200, [], 'New response', static function () {
            throw new \RuntimeException('Backend failure.');
        });

        try {
            $this->request('GET', '/');
            $this->fail('The backend error should be thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Backend failure.', $e->getMessage());
        }

        $this->assertTraceContains('stale');
        $this->assertFalse($this->store->isLocked(Request::create('/', 'GET')));
        $this->assertFalse($this->createStore()->isLocked(Request::create('/', 'GET')));
    }

    public function testDegradationWhenCacheLocked()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->cacheConfig['stale_while_revalidate'] = 10;

        // The presence of Last-Modified makes this cacheable (because Response::isValidateable() then).
        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=5', 'Last-Modified' => 'some while ago'], 'Old response');
        $this->request('GET', '/'); // warm the cache

        // Now, lock the cache
        $concurrentRequest = Request::create('/', 'GET');
        $this->store->lock($concurrentRequest);

        /*
         *  After 10s, the cached response has become stale. Yet, we're still within the "stale_while_revalidate"
         *  timeout so we may serve the stale response.
         */
        sleep(10);

        $this->store = $this->createStore(); // create another store instance that does not hold the current lock
        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('stale-while-revalidate');
        $this->assertEquals('Old response', $this->response->getContent());

        /*
         * Another 10s later, stale_while_revalidate is over. Resort to serving the old response, but
         * do so with a "server unavailable" message.
         */
        sleep(10);

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(503, $this->response->getStatusCode());
        $this->assertEquals('Old response', $this->response->getContent());
    }

    public function testDoesNotServeStaleWhileRevalidatingResponsesThatMustBeRevalidated()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->cacheConfig['stale_while_revalidate'] = 60;

        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=5, must-revalidate']);
        $this->request('GET', '/must-revalidate');
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=5, proxy-revalidate']);
        $this->request('GET', '/proxy-revalidate');

        $this->store->lock(Request::create('/must-revalidate'));
        $this->store->lock(Request::create('/proxy-revalidate'));

        sleep(10);

        $this->store = $this->createStore(); // create another store instance that does not hold the current locks

        $this->request('GET', '/must-revalidate');
        $this->assertHttpKernelIsNotCalled();
        $this->assertSame(503, $this->response->getStatusCode());

        $this->request('GET', '/proxy-revalidate');
        $this->assertHttpKernelIsNotCalled();
        $this->assertSame(503, $this->response->getStatusCode());
    }

    public function testDegradationWhenCacheLockedWithEsi()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->cacheConfig['stale_while_revalidate'] = 0;

        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'Old response <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 'public, s-maxage=5',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'Last-Modified' => 'some while ago',
                ],
            ],
            [
                'status' => 200,
                'body' => 'with fragment',
                'headers' => [
                    'Cache-Control' => 'public, s-maxage=60',
                ],
            ],
        ]);
        $this->request('GET', '/', [], [], true); // warm the cache
        $this->assertSame('Old response with fragment', $this->response->getContent());

        // Now, lock the cache
        $concurrentRequest = Request::create('/', 'GET');
        $this->store->lock($concurrentRequest);

        sleep(10);

        $this->store = $this->createStore(); // create another store instance that does not hold the current lock
        $this->request('GET', '/', [], [], true);
        $this->assertHttpKernelIsNotCalled();
        $this->assertSame(503, $this->response->getStatusCode());
        $this->assertSame('10', $this->response->headers->get('Retry-After'));
        $this->assertSame('Old response with fragment', $this->response->getContent());
    }

    public function testRevalidatesResponsesWithNoCacheDirectiveWhenCacheLocked()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->cacheConfig['stale_while_revalidate'] = 0;

        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=5, no-cache', 'ETag' => '"v1"'], 'Old response');
        $this->request('GET', '/');

        $this->store->lock(Request::create('/', 'GET'));

        sleep(10);

        $this->setNextResponse(304, ['Cache-Control' => 'public, max-age=5, no-cache', 'ETag' => '"v1"']);
        $this->store = $this->createStore(); // create another store instance that does not hold the current lock
        $this->request('GET', '/');

        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('valid');
        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertFalse($this->response->headers->has('Retry-After'));
        $this->assertSame('Old response', $this->response->getContent());
    }

    public function testHitBackendOnlyOnceWhenCacheWasLocked()
    {
        // Disable stale-while-revalidate, it circumvents waiting for the lock
        $this->cacheConfig['stale_while_revalidate'] = 0;

        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'initial response',
                'headers' => [
                    'Cache-Control' => 'public, no-cache',
                    'Last-Modified' => 'some while ago',
                ],
            ],
            [
                'status' => 304,
                'body' => '',
                'headers' => [
                    'Cache-Control' => 'public, no-cache',
                    'Last-Modified' => 'some while ago',
                ],
            ],
            [
                'status' => 500,
                'body' => 'The backend should not be called twice during revalidation',
                'headers' => [],
            ],
        ]);

        $this->request('GET', '/'); // warm the cache

        // Use a store that simulates a cache entry being locked upon first attempt
        $this->store = new class($this->storeDir) extends Store {
            private bool $hasLock = false;

            public function lock(Request $request): bool
            {
                $hasLock = $this->hasLock;
                $this->hasLock = true;

                return $hasLock;
            }

            public function isLocked(Request $request): bool
            {
                return false;
            }
        };

        $this->request('GET', '/'); // hit the cache with simulated lock/concurrency block

        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('initial response', $this->response->getContent());

        $traces = $this->cache->getTraces();
        $this->assertSame(['waiting', 'stale', 'valid', 'store'], current($traces));
    }

    public function testTraceAddedWhenCacheLocked()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        // Disable stale-while-revalidate, which circumvents blocking access
        $this->cacheConfig['stale_while_revalidate'] = 0;

        // The presence of Last-Modified makes this cacheable
        $this->setNextResponse(200, ['Cache-Control' => 'public, no-cache', 'Last-Modified' => 'some while ago'], 'Old response');
        $this->request('GET', '/'); // warm the cache

        $primedStore = $this->store;

        $this->store = $this->createStub(Store::class);
        $this->store->method('lookup')->willReturnCallback(static fn (Request $request) => $primedStore->lookup($request));
        // Assume the cache is locked at the first attempt, but immediately treat the lock as released afterwards
        $this->store->method('lock')->willReturnOnConsecutiveCalls(false, true);
        $this->store->method('isLocked')->willReturn(false);

        $this->request('GET', '/');

        $this->assertTraceContains('waiting');
    }

    public function testHitsCachedResponseWithSMaxAgeDirective()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() - 5);
        $this->setNextResponse(200, ['Date' => $time->format(\DATE_RFC2822), 'Cache-Control' => 's-maxage=10, max-age=0']);

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertLessThan(2, strtotime($this->responses[0]->headers->get('Date')) - strtotime($this->response->headers->get('Date')));
        $this->assertGreaterThan(0, $this->response->headers->get('Age'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
    }

    #[DataProvider('provideStatusCodesThatNeedExplicitFreshness')]
    public function testDoesNotAssignDefaultTtlToStatusCodesThatNeedExplicitFreshness(int $statusCode)
    {
        $this->cacheConfig['default_ttl'] = 10;
        $this->setNextResponse($statusCode, 3 === intdiv($statusCode, 100) ? ['Location' => '/login'] : [], 'Hello World');

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceNotContains('store');
        $this->assertFalse($this->response->headers->hasCacheControlDirective('s-maxage'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
    }

    public static function provideStatusCodesThatNeedExplicitFreshness(): iterable
    {
        yield [302];
        yield [303];
        yield [307];
        yield [500];
        yield [503];
    }

    public function testAssignsDefaultTtlToAnExplicitlyPublicRedirect()
    {
        $this->cacheConfig['default_ttl'] = 10;
        $this->setNextResponse(302, ['Cache-Control' => 'public', 'Location' => '/new'], 'Hello World');

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('store');
        $this->assertSame('public, s-maxage=10', $this->response->headers->get('Cache-Control'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertTraceContains('fresh');
    }

    public function testKeepsDefaultTtlWhenARevalidationReturnsA304()
    {
        $this->cacheConfig['default_ttl'] = 1;
        $this->setNextResponses([
            ['status' => 200, 'body' => 'OK', 'headers' => ['ETag' => '"v1"']],
            ['status' => 304, 'body' => '', 'headers' => ['ETag' => '"v1"']],
        ]);

        $this->request('GET', '/');
        sleep(2);

        $this->request('GET', '/');
        $this->assertTraceContains('valid');
        $this->assertTraceContains('store');
        $this->assertSame('public, s-maxage=1', $this->response->headers->get('Cache-Control'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertTraceContains('fresh');
    }

    public function testAssignsDefaultTtlWhenResponseHasNoFreshnessInformation()
    {
        $this->setNextResponse();

        $this->cacheConfig['default_ttl'] = 10;
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=10/', $this->response->headers->get('Cache-Control'));

        $this->cacheConfig['default_ttl'] = 10;
        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=10/', $this->response->headers->get('Cache-Control'));
    }

    public function testAssignsDefaultTtlWhenResponseHasNoFreshnessInformationAndAfterTtlWasExpired()
    {
        $this->setNextResponse();

        $this->cacheConfig['default_ttl'] = 2;
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));

        // expires the cache
        $values = $this->getMetaStorageValues();
        $this->assertCount(1, $values);
        $tmp = unserialize($values[0]);
        $time = \DateTimeImmutable::createFromTimestamp(time() - 5);
        $tmp[0][1]['date'] = $time->format(\DATE_RFC2822);
        $r = new \ReflectionObject($this->store);
        $m = $r->getMethod('save');
        $m->invoke($this->store, 'md'.hash('sha256', 'http://localhost/'), serialize($tmp));

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('invalid');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));

        $this->setNextResponse();

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));
    }

    public function testAssignsDefaultTtlWhenResponseHasNoFreshnessInformationAndAfterTtlWasExpiredWithStatus304()
    {
        $this->setNextResponse();

        $this->cacheConfig['default_ttl'] = 2;
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());

        // expires the cache
        $values = $this->getMetaStorageValues();
        $this->assertCount(1, $values);
        $tmp = unserialize($values[0]);
        $time = \DateTimeImmutable::createFromTimestamp(time() - 5);
        $tmp[0][1]['date'] = $time->format(\DATE_RFC2822);
        $r = new \ReflectionObject($this->store);
        $m = $r->getMethod('save');
        $m->invoke($this->store, 'md'.hash('sha256', 'http://localhost/'), serialize($tmp));

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('valid');
        $this->assertTraceContains('store');
        $this->assertTraceNotContains('miss');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertMatchesRegularExpression('/s-maxage=(2|3)/', $this->response->headers->get('Cache-Control'));
    }

    public function testDoesNotAssignDefaultTtlWhenResponseHasMustRevalidateDirective()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'must-revalidate']);

        $this->cacheConfig['default_ttl'] = 10;
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');
        $this->assertTraceNotContains('store');
        $this->assertDoesNotMatchRegularExpression('/s-maxage/', $this->response->headers->get('Cache-Control'));
        $this->assertEquals('Hello World', $this->response->getContent());
    }

    public function testDoesNotAssignDefaultTtlWhenResponseIsPrivate()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'private']);

        $this->cacheConfig['default_ttl'] = 10;
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertTraceNotContains('store');
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($this->response->headers->hasCacheControlDirective('s-maxage'));

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertTraceNotContains('fresh');
    }

    public function testFetchesFullResponseWhenCacheStaleAndNoValidatorsPresent()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time() + 5);
        $this->setNextResponse(200, ['Cache-Control' => 'public', 'Expires' => $time->format(\DATE_RFC2822)]);

        // build initial request
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('Date'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertNotNull($this->response->headers->get('Age'));
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());

        // go in and play around with the cached metadata directly ...
        $values = $this->getMetaStorageValues();
        $this->assertCount(1, $values);
        $tmp = unserialize($values[0]);
        $time = \DateTimeImmutable::createFromTimestamp(time());
        $tmp[0][1]['expires'] = $time->format(\DATE_RFC2822);
        $r = new \ReflectionObject($this->store);
        $m = $r->getMethod('save');
        $m->invoke($this->store, 'md'.hash('sha256', 'http://localhost/'), serialize($tmp));

        // build subsequent request; should be found but miss due to freshness
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertLessThanOrEqual(1, $this->response->headers->get('Age'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertTraceContains('stale');
        $this->assertTraceNotContains('fresh');
        $this->assertTraceNotContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Hello World', $this->response->getContent());
    }

    public function testValidatesCachedResponsesWithLastModifiedAndNoFreshnessInformation()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) use ($time) {
            $response->headers->set('Cache-Control', 'public');
            $response->headers->set('Last-Modified', $time->format(\DATE_RFC2822));
            if ($time->format(\DATE_RFC2822) == $request->headers->get('IF_MODIFIED_SINCE')) {
                $response->setStatusCode(304);
                $response->setContent('');
            }
        });

        // build initial request
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('Last-Modified'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertTraceNotContains('stale');

        // build subsequent request; should be found but miss due to freshness
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('Last-Modified'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertLessThanOrEqual(1, $this->response->headers->get('Age'));
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('valid');
        $this->assertTraceContains('store');
        $this->assertTraceNotContains('miss');
    }

    public function testValidatesCachedResponsesUseSameHttpMethod()
    {
        $this->setNextResponse(200, [], 'Hello World', function ($request, $response) {
            $this->assertSame('OPTIONS', $request->getMethod());
        });

        // build initial request
        $this->request('OPTIONS', '/');

        // build subsequent request
        $this->request('OPTIONS', '/');
    }

    public function testValidatesCachedResponsesWithETagAndNoFreshnessInformation()
    {
        $this->setNextResponse(200, [], 'Hello World', function ($request, $response) {
            $this->assertFalse($request->headers->has('If-Modified-Since'));
            $response->headers->set('Cache-Control', 'public');
            $response->headers->set('ETag', '"12345"');
            if ($response->getETag() == $request->headers->get('IF_NONE_MATCH')) {
                $response->setStatusCode(304);
                $response->setContent('');
            }
        });

        // build initial request
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('ETag'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        // build subsequent request; should be found but miss due to freshness
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertNotNull($this->response->headers->get('ETag'));
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $this->assertLessThanOrEqual(1, $this->response->headers->get('Age'));
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('valid');
        $this->assertTraceContains('store');
        $this->assertTraceNotContains('miss');
    }

    public function testValidationAddsTheVaryHeaderOfThe304ToTheCachedResponse()
    {
        $this->setNextResponses([
            ['status' => 200, 'body' => 'Good morning', 'headers' => ['Cache-Control' => 'public', 'ETag' => '"en"', 'Vary' => 'X-Theme']],
            ['status' => 304, 'body' => '', 'headers' => ['Cache-Control' => 'public, s-maxage=600', 'ETag' => '"en"', 'Vary' => ['Accept-Encoding', 'accept-language, x-theme']]],
            ['status' => 200, 'body' => 'Guten Tag', 'headers' => ['Cache-Control' => 'public, s-maxage=600', 'ETag' => '"de"', 'Vary' => 'Accept-Language']],
        ]);

        $this->request('GET', '/', ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $this->request('GET', '/', ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $this->assertTraceContains('valid');
        $this->assertSame('Good morning', $this->response->getContent());
        $this->assertSame(['X-Theme', 'Accept-Encoding', 'accept-language'], $this->response->getVary());

        $this->request('GET', '/', ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        $this->assertTraceContains('miss');
        $this->assertSame('Guten Tag', $this->response->getContent());

        $this->request('GET', '/', ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $this->assertTraceContains('fresh');
        $this->assertSame('Good morning', $this->response->getContent());
    }

    public function testValidationDoesNotRefreshTheCachedEntryWithTheEtagsOfTheClient()
    {
        $version = 1;
        $this->setNextResponse(200, [], '', static function (Request $request, Response $response) use (&$version) {
            $response->headers->set('Cache-Control', 'public');
            $response->setEtag('v'.$version);
            if (!$response->isNotModified($request)) {
                $response->setContent('version '.$version);
            }
        });

        foreach (['"v2"', 'W/"v2"', "\t\"v2\"", '*', '"foo", *', 'W/*', "\t*"] as $i => $ifNoneMatch) {
            $version = 1;
            $this->request('GET', '/'.$i);
            $this->assertSame('version 1', $this->response->getContent());

            $version = 2;
            $this->request('GET', '/'.$i, ['HTTP_IF_NONE_MATCH' => $ifNoneMatch]);
            $this->assertHttpKernelIsCalled();
            $this->assertSame('"v2"', $this->response->getEtag());

            $this->request('GET', '/'.$i);
            $this->assertSame('version 2', $this->response->getContent());
            $this->assertSame('"v2"', $this->response->getEtag());
        }
    }

    public function testValidationDoesNotRefreshTheCachedEntryWithTheLastModifiedDateOfTheClient()
    {
        $lastModified = null;
        $this->setNextResponse(200, [], '', static function (Request $request, Response $response) use (&$lastModified) {
            if (!$lastModified) {
                $response->headers->set('Cache-Control', 'public, s-maxage=60, no-cache');
                $response->setStatusCode(404);
                $response->setContent('not found');

                return;
            }

            $response->headers->set('Cache-Control', 'public, s-maxage=60');
            $response->setLastModified($lastModified);
            if (!$response->isNotModified($request)) {
                $response->setContent('created');
            }
        });

        $this->request('GET', '/');
        $this->assertSame(404, $this->response->getStatusCode());
        $this->assertTraceContains('store');

        $lastModified = new \DateTime('-1 hour');
        $this->request('GET', '/', ['HTTP_IF_MODIFIED_SINCE' => (new \DateTime('+1 day'))->format(\DATE_RFC2822)]);
        $this->assertHttpKernelIsCalled();
        $this->assertSame(304, $this->response->getStatusCode());

        $this->request('GET', '/');
        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertSame('created', $this->response->getContent());
    }

    public function testServesResponseWhileFreshAndRevalidatesWithLastModifiedInformation()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());

        $this->setNextResponse(200, [], 'Hello World', static function (Request $request, Response $response) use ($time) {
            $response->setSharedMaxAge(10);
            $response->headers->set('Last-Modified', $time->format(\DATE_RFC2822));
        });

        // prime the cache
        $this->request('GET', '/');

        // next request before s-maxage has expired: Serve from cache
        // without hitting the backend
        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('fresh');

        sleep(15); // expire the cache

        $this->setNextResponse(304, [], '', function (Request $request, Response $response) use ($time) {
            $this->assertEquals($time->format(\DATE_RFC2822), $request->headers->get('IF_MODIFIED_SINCE'));
        });

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('valid');
    }

    public function testReplacesCachedResponsesWhenValidationResultsInNon304Response()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());
        $count = 0;
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) use ($time, &$count) {
            $response->headers->set('Last-Modified', $time->format(\DATE_RFC2822));
            $response->headers->set('Cache-Control', 'public');
            switch (++$count) {
                case 1:
                    $response->setContent('first response');
                    break;
                case 2:
                    $response->setContent('second response');
                    break;
                case 3:
                    $response->setContent('');
                    $response->setStatusCode(304);
                    break;
            }
        });

        // first request should fetch from backend and store in cache
        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('first response', $this->response->getContent());

        // second request is validated, is invalid, and replaces cached entry
        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('second response', $this->response->getContent());

        // third response is validated, valid, and returns cached entry
        $this->request('GET', '/');
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('second response', $this->response->getContent());

        $this->assertEquals(3, $count);
    }

    public function testPassesHeadRequestsThroughDirectlyOnPass()
    {
        $this->setNextResponse(200, [], 'Hello World', function ($request, $response) {
            $response->setContent('');
            $response->setStatusCode(200);
            $this->assertEquals('HEAD', $request->getMethod());
        });

        $this->request('HEAD', '/', ['HTTP_EXPECT' => 'something ...']);
        $this->assertHttpKernelIsCalled();
        $this->assertEquals('', $this->response->getContent());
    }

    public function testUsesCacheToRespondToHeadRequestsWhenFresh()
    {
        $this->setNextResponse(200, [], 'Hello World', function ($request, $response) {
            $response->headers->set('Cache-Control', 'public, max-age=10');
            $response->setContent('Hello World');
            $response->setStatusCode(200);
            $this->assertNotEquals('HEAD', $request->getMethod());
        });

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals('Hello World', $this->response->getContent());

        $this->request('HEAD', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('', $this->response->getContent());
        $this->assertEquals(\strlen('Hello World'), $this->response->headers->get('Content-Length'));
    }

    public function testSendsNoContentWhenFresh()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) use ($time) {
            $response->headers->set('Cache-Control', 'public, max-age=10');
            $response->headers->set('Last-Modified', $time->format(\DATE_RFC2822));
        });

        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals('Hello World', $this->response->getContent());

        $this->request('GET', '/', ['HTTP_IF_MODIFIED_SINCE' => $time->format(\DATE_RFC2822)]);
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(304, $this->response->getStatusCode());
        $this->assertEquals('', $this->response->getContent());
    }

    public function testInvalidatesCachedResponsesOnPost()
    {
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) {
            if ('GET' == $request->getMethod()) {
                $response->setStatusCode(200);
                $response->headers->set('Cache-Control', 'public, max-age=500');
                $response->setContent('Hello World');
            } elseif ('POST' == $request->getMethod()) {
                $response->setStatusCode(303);
                $response->headers->set('Location', '/');
                $response->headers->remove('Cache-Control');
                $response->setContent('');
            }
        });

        // build initial request to enter into the cache
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        // make sure it is valid
        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('fresh');

        // now POST to same URL
        $this->request('POST', '/helloworld');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals('/', $this->response->headers->get('Location'));
        $this->assertTraceContains('invalidate');
        $this->assertTraceContains('pass');
        $this->assertEquals('', $this->response->getContent());

        // now make sure it was actually invalidated
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Hello World', $this->response->getContent());
        $this->assertTraceContains('stale');
        $this->assertTraceContains('invalid');
        $this->assertTraceContains('store');
    }

    public function testInvalidatesLocationOfRequestWithHeadersOnlyInTheHeaderBag()
    {
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) {
            if ('POST' === $request->getMethod()) {
                $response->setStatusCode(303);
                $response->headers->set('Location', '/');
            } else {
                $response->headers->set('Cache-Control', 'public, max-age=500');
            }
        });

        // without Forwarded in the trusted header set, the host of the request isn't forwarded in the server bag
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        try {
            $this->request('GET', '/', [], [], false, ['Host' => 'example.com']);
            $this->assertTraceContains('store');

            $this->request('POST', '/helloworld', [], [], false, ['Host' => 'example.com']);
            $this->assertTraceContains('invalidate');

            $this->request('GET', '/', [], [], false, ['Host' => 'example.com']);
            $this->assertHttpKernelIsCalled();
            $this->assertTraceContains('stale');
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    #[DataProvider('provideLocationsOfAnotherOrigin')]
    public function testDoesNotInvalidateLocationOfAnotherOrigin(string $location)
    {
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) use ($location) {
            if ('POST' === $request->getMethod()) {
                $response->setStatusCode(201);
                $response->headers->set('Location', $location);
                $response->headers->set('Content-Location', $location);
            } else {
                $response->headers->set('Cache-Control', 'public, max-age=500');
            }
        });

        $this->request('GET', 'http://example.com/');
        $this->request('GET', $location);

        $this->request('POST', 'http://example.com/items');
        $this->assertTraceContains('invalidate');

        foreach (['http://example.com/', $location] as $uri) {
            $this->request('GET', $uri);
            $this->assertHttpKernelIsNotCalled();
            $this->assertTraceContains('fresh');
        }
    }

    public static function provideLocationsOfAnotherOrigin(): iterable
    {
        yield 'host' => ['http://other.example.com/'];
        yield 'scheme' => ['https://example.com/'];
        yield 'port' => ['http://example.com:8080/'];
    }

    public function testDoesNotInvalidateLocationOfAnotherHostWhenTheHostIsNotForwarded()
    {
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) {
            if ('POST' === $request->getMethod()) {
                $response->setStatusCode(201);
                $response->headers->set('Location', 'http://other.example.com/');
            } else {
                $response->headers->set('Cache-Control', 'public, max-age=500');
            }
        });

        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        try {
            $this->request('GET', 'http://other.example.com/');

            $this->request('POST', 'http://example.com/items');
            $this->assertTraceContains('invalidate');

            $this->request('GET', 'http://other.example.com/');
            $this->assertHttpKernelIsNotCalled();
            $this->assertTraceContains('fresh');
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public function testInvalidatesAbsoluteLocationOfTheSameOrigin()
    {
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) {
            if ('POST' === $request->getMethod()) {
                $response->setStatusCode(201);
                $response->headers->set('Location', 'http://EXAMPLE.com:80/');
            } else {
                $response->headers->set('Cache-Control', 'public, max-age=500');
            }
        });

        $this->request('GET', 'http://example.com/');
        $this->assertTraceContains('store');

        $this->request('POST', 'http://example.com/items');
        $this->assertTraceContains('invalidate');

        $this->request('GET', 'http://example.com/');
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('stale');
    }

    public function testServesFromCacheWhenHeadersMatch()
    {
        $count = 0;
        $this->setNextResponse(200, ['Cache-Control' => 'max-age=10000'], '', static function ($request, $response) use (&$count) {
            $response->headers->set('Vary', 'Accept User-Agent Foo');
            $response->headers->set('Cache-Control', 'public, max-age=10');
            $response->headers->set('X-Response-Count', ++$count);
            $response->setContent($request->headers->get('USER_AGENT'));
        });

        $this->request('GET', '/', ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Bob/1.0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Bob/1.0', $this->response->getContent());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');

        $this->request('GET', '/', ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Bob/1.0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Bob/1.0', $this->response->getContent());
        $this->assertTraceContains('fresh');
        $this->assertTraceNotContains('store');
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
    }

    public function testQueryWithMorePairsThanMaxInputVarsIsNotStoredForAnotherQuery()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=300'], '', static function (Request $request, Response $response) {
            $response->setContent('lang='.$request->query->get('lang'));
        });

        // PHP stops reading at max_input_vars pairs and counts the ones that declare no parameter
        @$this->request('GET', '/?lang=xx'.str_repeat('&+', (int) \ini_get('max_input_vars') - 1).'&lang=fr');
        $this->assertSame('lang=xx', $this->response->getContent());

        $this->request('GET', '/?lang=fr');
        $this->assertSame('lang=fr', $this->response->getContent());
        $this->assertTraceContains('miss');

        $this->request('GET', '/?lang=fr');
        $this->assertSame('lang=fr', $this->response->getContent());
        $this->assertTraceContains('fresh');
    }

    public function testStoresMultipleResponsesWhenHeadersDiffer()
    {
        $count = 0;
        $this->setNextResponse(200, ['Cache-Control' => 'max-age=10000'], '', static function ($request, $response) use (&$count) {
            $response->headers->set('Vary', 'Accept User-Agent Foo');
            $response->headers->set('Cache-Control', 'public, max-age=10');
            $response->headers->set('X-Response-Count', ++$count);
            $response->setContent($request->headers->get('USER_AGENT'));
        });

        $this->request('GET', '/', ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Bob/1.0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('Bob/1.0', $this->response->getContent());
        $this->assertEquals(1, $this->response->headers->get('X-Response-Count'));

        $this->request('GET', '/', ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Bob/2.0']);
        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');
        $this->assertTraceContains('store');
        $this->assertEquals('Bob/2.0', $this->response->getContent());
        $this->assertEquals(2, $this->response->headers->get('X-Response-Count'));

        $this->request('GET', '/', ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Bob/1.0']);
        $this->assertTraceContains('fresh');
        $this->assertEquals('Bob/1.0', $this->response->getContent());
        $this->assertEquals(1, $this->response->headers->get('X-Response-Count'));

        $this->request('GET', '/', ['HTTP_ACCEPT' => 'text/html', 'HTTP_USER_AGENT' => 'Bob/2.0']);
        $this->assertTraceContains('fresh');
        $this->assertEquals('Bob/2.0', $this->response->getContent());
        $this->assertEquals(2, $this->response->headers->get('X-Response-Count'));

        $this->request('GET', '/', ['HTTP_USER_AGENT' => 'Bob/2.0']);
        $this->assertTraceContains('miss');
        $this->assertEquals('Bob/2.0', $this->response->getContent());
        $this->assertEquals(3, $this->response->headers->get('X-Response-Count'));
    }

    public function testDoesNotServeResponsesThatVaryOnEverythingFromTheCache()
    {
        $this->setNextResponse(200, [], '', static function ($request, $response) {
            $response->setSharedMaxAge(10);
            $response->setVary('*');
            $response->setContent($request->getClientIp());
        });

        $this->request('GET', '/', ['REMOTE_ADDR' => '198.51.100.1']);
        $this->assertSame('198.51.100.1', $this->response->getContent());

        $this->request('GET', '/', ['REMOTE_ADDR' => '198.51.100.2']);
        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertSame('198.51.100.2', $this->response->getContent());
    }

    public function testShouldCatchExceptions()
    {
        $this->catchExceptions();

        $this->setNextResponse();
        $this->request('GET', '/');

        $this->assertExceptionsAreCaught();
    }

    public function testShouldCatchExceptionsWhenReloadingAndNoCacheRequest()
    {
        $this->catchExceptions();

        $this->setNextResponse();
        $this->cacheConfig['allow_reload'] = true;
        $this->request('GET', '/', [], [], false, ['Pragma' => 'no-cache']);

        $this->assertExceptionsAreCaught();
    }

    public function testShouldNotCatchExceptions()
    {
        $this->catchExceptions(false);

        $this->setNextResponse();
        $this->request('GET', '/');

        $this->assertExceptionsAreNotCaught();
    }

    public function testDoesNotPassInvalidRequestsWhenLookupFails()
    {
        $this->setNextResponse();
        $this->cacheConfig['debug'] = false;

        Request::setTrustedHosts(['^example\.com$']);
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_PROTO);

        $invalidRequests = [
            [['HTTP_HOST' => 'untrusted.example.org'], 'Untrusted Host "untrusted.example.org".'],
            [['HTTP_HOST' => 'example.com:'], 'Invalid Host "example.com:".'],
            [['HTTP_HOST' => 'example.com', 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_FORWARDED' => 'proto=http', 'HTTP_X_FORWARDED_PROTO' => 'https'], 'The request has both a trusted "FORWARDED" header and a trusted "X_FORWARDED_PROTO" header'],
        ];

        try {
            foreach ($invalidRequests as [$server, $message]) {
                try {
                    $this->request('GET', '/', $server);
                    $this->fail(\sprintf('The request should have been rejected with "%s".', $message));
                } catch (\UnexpectedValueException $e) {
                    $this->assertStringStartsWith($message, $e->getMessage());
                }

                $this->assertHttpKernelIsNotCalled();
                $this->assertTraceContains('lookup-failed');
            }
        } finally {
            Request::setTrustedHosts([]);
            Request::setTrustedProxies([], -1);
        }
    }

    public function testEsiCacheSendsTheLowestTtl()
    {
        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/foo" /> <esi:include src="/bar" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=300',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hello World!',
                'headers' => ['Cache-Control' => 's-maxage=200'],
            ],
            [
                'status' => 200,
                'body' => 'My name is Bobby.',
                'headers' => ['Cache-Control' => 's-maxage=100'],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertEquals('Hello World! My name is Bobby.', $this->response->getContent());

        $this->assertEquals(100, $this->response->getTtl());
    }

    public function testEsiCacheSendsTheVaryOfEmbeddedResponses()
    {
        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/foo" /> <esi:include src="/bar" />',
                'headers' => [
                    'Cache-Control' => 'public, s-maxage=300',
                    'Vary' => 'Accept-Language',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hello World!',
                'headers' => ['Cache-Control' => 'public, s-maxage=300', 'Vary' => 'Cookie'],
            ],
            [
                'status' => 200,
                'body' => 'My name is Bobby.',
                'headers' => ['Cache-Control' => 'public, s-maxage=300', 'Vary' => 'accept-language'],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertEquals('Hello World! My name is Bobby.', $this->response->getContent());
        $this->assertSame(['Accept-Language', 'Cookie'], $this->response->getVary());

        $this->request('GET', '/', [], [], true);
        $this->assertTraceContains('fresh');
        $this->assertEquals('Hello World! My name is Bobby.', $this->response->getContent());
        $this->assertSame(['Accept-Language', 'Cookie'], $this->response->getVary());
    }

    public function testEsiCacheSendsTheLowestTtlForHeadRequests()
    {
        $responses = [
            [
                'status' => 200,
                'body' => 'I am a long-lived main response, but I embed a short-lived resource: <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=300',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'I am a short-lived resource',
                'headers' => ['Cache-Control' => 's-maxage=100'],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('HEAD', '/', [], [], true);

        $this->assertSame('', $this->response->getContent());
        $this->assertEquals(100, $this->response->getTtl());
    }

    public function testEsiCacheIncludesEmbeddedResponseContentWhenMainResponseFailsRevalidationAndEmbeddedResponseIsFresh()
    {
        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'main <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=0', // goes stale immediately
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:00:00 +0000',
                ],
            ],
            [
                'status' => 200,
                'body' => 'embedded',
                'headers' => [
                    'Cache-Control' => 's-maxage=10', // stays fresh
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:05:00 +0000',
                ],
            ],
        ]);

        // prime the cache
        $this->request('GET', '/', [], [], true);
        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertSame('main embedded', $this->response->getContent());
        $this->assertSame('Mon, 12 Aug 2024 10:05:00 +0000', $this->response->getLastModified()->format(\DATE_RFC2822)); // max of both values

        $this->setNextResponses([
            [
                // On the next request, the main response has an updated Last-Modified (main page was modified)...
                'status' => 200,
                'body' => 'main <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=0',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:10:00 +0000',
                ],
            ],
            // no revalidation request happens for the embedded response, since it is still fresh
        ]);

        // Re-request with Last-Modified time that we received when the cache was primed
        $this->request('GET', '/', ['HTTP_IF_MODIFIED_SINCE' => 'Mon, 12 Aug 2024 10:05:00 +0000'], [], true);

        $this->assertSame(200, $this->response->getStatusCode());

        // The cache should use the content ("embedded") from the cached entry
        $this->assertSame('main embedded', $this->response->getContent());

        $traces = $this->cache->getTraces();
        $this->assertSame(['stale', 'invalid', 'store'], $traces['GET /']);

        // The embedded resource was still fresh
        $this->assertSame(['fresh'], $traces['GET /foo']);
    }

    public function testEsiCacheIncludesEmbeddedResponseContentWhenMainResponseFailsRevalidationAndEmbeddedResponseIsValid()
    {
        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'main <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=0', // goes stale immediately
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:00:00 +0000',
                ],
            ],
            [
                'status' => 200,
                'body' => 'embedded',
                'headers' => [
                    'Cache-Control' => 's-maxage=0', // goes stale immediately
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:05:00 +0000',
                ],
            ],
        ]);

        // prime the cache
        $this->request('GET', '/', [], [], true);
        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertSame('main embedded', $this->response->getContent());
        $this->assertSame('Mon, 12 Aug 2024 10:05:00 +0000', $this->response->getLastModified()->format(\DATE_RFC2822)); // max of both values

        $this->setNextResponses([
            [
                // On the next request, the main response has an updated Last-Modified (main page was modified)...
                'status' => 200,
                'body' => 'main <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=0',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:10:00 +0000',
                ],
            ],
            [
                // We have a stale cache entry for the embedded response which will be revalidated.
                // Let's assume the resource did not change, so the controller sends a 304 without content body.
                'status' => 304,
                'body' => '',
                'headers' => [
                    'Cache-Control' => 's-maxage=0',
                ],
            ],
        ]);

        // Re-request with Last-Modified time that we received when the cache was primed
        $this->request('GET', '/', ['HTTP_IF_MODIFIED_SINCE' => 'Mon, 12 Aug 2024 10:05:00 +0000'], [], true);

        $this->assertSame(200, $this->response->getStatusCode());

        // The cache should use the content ("embedded") from the cached entry
        $this->assertSame('main embedded', $this->response->getContent());

        $traces = $this->cache->getTraces();
        $this->assertSame(['stale', 'invalid', 'store'], $traces['GET /']);

        // Check that the embedded resource was successfully revalidated
        $this->assertSame(['stale', 'valid', 'store'], $traces['GET /foo']);
    }

    public function testEsiCacheIncludesEmbeddedResponseContentWhenMainAndEmbeddedResponseAreFresh()
    {
        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'main <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=10',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:05:00 +0000',
                ],
            ],
            [
                'status' => 200,
                'body' => 'embedded',
                'headers' => [
                    'Cache-Control' => 's-maxage=10',
                    'Last-Modified' => 'Mon, 12 Aug 2024 10:00:00 +0000',
                ],
            ],
        ]);

        // prime the cache
        $this->request('GET', '/', [], [], true);
        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertSame('main embedded', $this->response->getContent());
        $this->assertSame('Mon, 12 Aug 2024 10:05:00 +0000', $this->response->getLastModified()->format(\DATE_RFC2822));

        // Assume that a client received 'Mon, 12 Aug 2024 10:00:00 +0000' as last-modified information in the past. This may, for example,
        // be the case when the "main" response at that point had an older Last-Modified time, so the embedded response's Last-Modified time
        // governed the result for the combined response. In other words, the client received a Last-Modified time that still validates the
        // embedded response as of now, but no longer matches the Last-Modified time of the "main" resource.
        // Now this client does a revalidation request.
        $this->request('GET', '/', ['HTTP_IF_MODIFIED_SINCE' => 'Mon, 12 Aug 2024 10:00:00 +0000'], [], true);

        $this->assertSame(200, $this->response->getStatusCode());

        // The cache should use the content ("embedded") from the cached entry
        $this->assertSame('main embedded', $this->response->getContent());

        $traces = $this->cache->getTraces();
        $this->assertSame(['fresh'], $traces['GET /']);

        // Check that the embedded resource was successfully revalidated
        $this->assertSame(['fresh'], $traces['GET /foo']);
    }

    public function testEsiCacheForceValidation()
    {
        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/foo" /> <esi:include src="/bar" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=300',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hello World!',
                'headers' => ['ETag' => 'foobar'],
            ],
            [
                'status' => 200,
                'body' => 'My name is Bobby.',
                'headers' => ['Cache-Control' => 's-maxage=100'],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertEquals('Hello World! My name is Bobby.', $this->response->getContent());
        $this->assertNull($this->response->getTtl());
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('no-cache'));
    }

    public function testEsiCacheForceValidationForHeadRequests()
    {
        $responses = [
            [
                'status' => 200,
                'body' => 'I am the main response and use expiration caching, but I embed another resource: <esi:include src="/foo" />',
                'headers' => [
                    'Cache-Control' => 's-maxage=300',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'I am the embedded resource and use validation caching',
                'headers' => ['ETag' => 'foobar'],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('HEAD', '/', [], [], true);

        // The response has been assembled from expiration and validation based resources
        // This can neither be cached nor revalidated, so it should be private/no cache
        $this->assertSame('', $this->response->getContent());
        $this->assertNull($this->response->getTtl());
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($this->response->headers->hasCacheControlDirective('no-cache'));
    }

    public function testEsiCacheRestrictsTargetedFieldsWhenEmbeddedResponseIsPrivate()
    {
        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/foo" /> Catalogue',
                'headers' => [
                    'Cache-Control' => 'public, s-maxage=300',
                    'CDN-Cache-Control' => 'max-age=3600',
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Signed in as alice.',
                'headers' => ['Cache-Control' => 'private'],
            ],
            [
                'status' => 200,
                'body' => 'Signed in as bob.',
                'headers' => ['Cache-Control' => 'private'],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertSame('Signed in as alice. Catalogue', $this->response->getContent());
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertSame($this->response->headers->get('Cache-Control'), $this->response->headers->get('CDN-Cache-Control'));

        $this->request('GET', '/', [], [], true);
        $this->assertSame('Signed in as bob. Catalogue', $this->response->getContent());
        $this->assertSame(['fresh'], $this->cache->getTraces()['GET /']);
        $this->assertTrue($this->response->headers->hasCacheControlDirective('private'));
        $this->assertSame($this->response->headers->get('Cache-Control'), $this->response->headers->get('CDN-Cache-Control'));
    }

    public function testEsiRecalculateContentLengthHeader()
    {
        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/foo" />',
                'headers' => [
                    'Content-Length' => 26,
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hello World!',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertEquals('Hello World!', $this->response->getContent());
        $this->assertEquals(12, $this->response->headers->get('Content-Length'));
    }

    public function testEsiFragmentErrorClosesTheOutputBuffer()
    {
        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'Main <esi:include src="/foo" />',
                'headers' => [
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 500,
                'body' => 'Broken fragment',
                'headers' => [],
            ],
        ]);

        $level = ob_get_level();

        try {
            $this->request('GET', '/', [], [], true);
            $this->fail('The fragment error should be thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Error when rendering "http://localhost/foo" (Status code is 500).', $e->getMessage());
        }

        $this->assertSame($level, ob_get_level());
    }

    public function testEsiNestedFragmentErrorIsIgnored()
    {
        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'Main <esi:include src="/foo" onerror="continue" /> end',
                'headers' => [
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Foo <esi:include src="/bar" /> foo end',
                'headers' => [
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 500,
                'body' => 'Broken fragment',
                'headers' => [],
            ],
        ]);

        $level = ob_get_level();
        $this->request('GET', '/', [], [], true);

        $this->assertSame('Main  end', $this->response->getContent());
        $this->assertSame($level, ob_get_level());
    }

    public function testEsiIncludesStopAtMaxDepth()
    {
        $responses = [];
        for ($i = 0; $i < 17; ++$i) {
            $responses[] = [
                'status' => 200,
                'body' => $i.'<esi:include src="/'.($i + 1).'" onerror="continue" />',
                'headers' => ['Surrogate-Control' => 'content="ESI/1.0"'],
            ];
        }
        $responses[] = ['status' => 200, 'body' => '17', 'headers' => []];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertSame(implode('', range(0, 15)), $this->response->getContent());
    }

    public function testEsiRecalculateContentLengthHeaderForHeadRequest()
    {
        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/foo" />',
                'headers' => [
                    'Content-Length' => 26,
                    'Surrogate-Control' => 'content="ESI/1.0"',
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hello World!',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('HEAD', '/', [], [], true);

        // https://www.w3.org/Protocols/rfc2616/rfc2616-sec14.html#sec14.13
        // "The Content-Length entity-header field indicates the size of the entity-body,
        // in decimal number of OCTETs, sent to the recipient or, in the case of the HEAD
        // method, the size of the entity-body that would have been sent had the request
        // been a GET."
        $this->assertSame('', $this->response->getContent());
        $this->assertEquals(12, $this->response->headers->get('Content-Length'));
    }

    public function testBackendCannotSetBodyFileHeader()
    {
        $file = sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__).'.txt';
        file_put_contents($file, 'contents of a local file');

        try {
            $this->setNextResponse(200, ['X-Body-File' => $file], 'backend body');
            $this->request('GET', '/');

            $this->assertSame('backend body', $this->response->getContent());
            $this->assertFalse($this->response->headers->has('X-Body-File'));
        } finally {
            @unlink($file);
        }
    }

    public function testBackendCannotSetBodyEvalHeader()
    {
        $boundary = str_repeat('b', HttpCache::BODY_EVAL_BOUNDARY_LENGTH);
        $body = $boundary.'start'.$boundary."/embedded\n\n\nend".$boundary;

        $this->setNextResponses([
            [
                'status' => 200,
                'body' => $body,
                'headers' => ['X-Body-Eval' => 'ESI'],
            ],
            [
                'status' => 200,
                'body' => 'embedded content',
                'headers' => [],
            ],
        ]);

        $this->request('GET', '/', [], [], true);

        $this->assertSame($body, $this->response->getContent());
        $this->assertFalse($this->response->headers->has('X-Body-Eval'));
    }

    public function testBackendCannotSetContentDigestHeader()
    {
        $this->setNextResponse(200, ['X-Content-Digest' => 'from-the-backend'], 'backend body');
        $this->request('GET', '/');

        $this->assertSame('backend body', $this->response->getContent());
        $this->assertFalse($this->response->headers->has('X-Content-Digest'));
    }

    public function testClientIpIsAlwaysLocalhostForForwardedRequests()
    {
        $this->setNextResponse();
        $this->request('GET', '/', ['REMOTE_ADDR' => '10.0.0.1']);

        $this->kernel->assert(function ($backendRequest) {
            $this->assertSame('127.0.0.1', $backendRequest->server->get('REMOTE_ADDR'));
        });
    }

    #[DataProvider('getTrustedProxyData')]
    public function testHttpCacheIsSetAsATrustedProxy(array $existing)
    {
        Request::setTrustedProxies($existing, Request::HEADER_X_FORWARDED_FOR);

        $this->setNextResponse();
        $this->request('GET', '/', ['REMOTE_ADDR' => '10.0.0.1']);
        $this->assertSame($existing, Request::getTrustedProxies());

        $this->kernel->assert(function ($backendRequest) use ($existing) {
            $this->assertSame($existing, Request::getTrustedProxies());
            $this->assertTrue($backendRequest->isFromTrustedProxy());
            $this->assertSame('10.0.0.1', $backendRequest->getClientIp());
        });

        Request::setTrustedProxies([], -1);
    }

    public static function getTrustedProxyData()
    {
        return [
            [[]],
            [['10.0.0.2']],
            [['10.0.0.2', '127.0.0.1']],
        ];
    }

    #[DataProvider('getForwardedData')]
    public function testForwarderHeaderForForwardedRequests($forwarded, $expected)
    {
        $this->setNextResponse();
        $server = ['REMOTE_ADDR' => '10.0.0.1'];
        if (null !== $forwarded) {
            Request::setTrustedProxies($server, -1);
            $server['HTTP_FORWARDED'] = $forwarded;
        }
        $this->request('GET', '/', $server);

        $this->kernel->assert(function ($backendRequest) use ($expected) {
            $this->assertSame($expected, $backendRequest->headers->get('Forwarded'));
        });

        Request::setTrustedProxies([], -1);
    }

    public static function getForwardedData()
    {
        return [
            [null, 'for="10.0.0.1";host="localhost";proto=http'],
            ['for=10.0.0.2', 'for="10.0.0.2";host="localhost";proto=http, for="10.0.0.1"'],
            ['for=10.0.0.2, for=10.0.0.3', 'for="10.0.0.2";host="localhost";proto=http, for="10.0.0.3", for="10.0.0.1"'],
        ];
    }

    public function testEsiFragmentVaryingOnCookieIsNotSharedWhenHeadersAreOnlyInTheHeaderBag()
    {
        $this->setNextResponse(200, [], '', static function ($request, $response) {
            if ('/greeting' !== $request->getPathInfo()) {
                $response->setContent('<esi:include src="/greeting" />');
                $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');

                return;
            }

            $response->setContent('Hello '.$request->cookies->get('customer').' on '.$request->getHost());
            $response->setPublic();
            $response->setSharedMaxAge(600);
            $response->setVary('Cookie');
        });

        $this->request('GET', '/', [], ['customer' => 'alice'], true, ['Host' => 'example.com', 'Cookie' => 'customer=alice']);
        $this->assertSame('Hello alice on example.com', $this->response->getContent());

        $this->request('GET', '/', [], ['customer' => 'bob'], true, ['Host' => 'example.com', 'Cookie' => 'customer=bob']);
        $this->assertSame('Hello bob on example.com', $this->response->getContent());
    }

    public function testValidationOfEsiFragmentsDoesNotRefreshThemWithTheEtagsOfTheClient()
    {
        $version = 1;
        $this->setNextResponse(200, [], '', static function (Request $request, Response $response) use (&$version) {
            if ('/' === $request->getPathInfo()) {
                $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
                $response->setContent('main <esi:include src="/foo" />');

                return;
            }

            $response->headers->set('Cache-Control', 'public');
            $response->setEtag('v'.$version);
            if (!$response->isNotModified($request)) {
                $response->setContent('version '.$version);
            }
        });

        $this->request('GET', '/', [], [], true);
        $this->assertSame('main version 1', $this->response->getContent());

        $version = 2;
        $this->request('GET', '/', ['HTTP_IF_NONE_MATCH' => '*'], [], true);

        $this->request('GET', '/', [], [], true);
        $this->assertSame('main version 2', $this->response->getContent());
    }

    #[DataProvider('provideConditionalHeaders')]
    public function testEsiFragmentsAreNotCheckedAgainstTheConditionalHeadersOfTheClient(array $server)
    {
        $this->setNextResponse(200, [], '', static function (Request $request, Response $response) {
            if ('/' === $request->getPathInfo()) {
                $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
                $response->setContent('main <esi:include src="/foo" />');

                return;
            }

            $response->setContent('fragment');
            $response->setEtag('v1');
            $response->setLastModified(new \DateTime('2024-08-12 10:00:00'));
        });

        $this->request('GET', '/', $server, [], true);

        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertSame('main fragment', $this->response->getContent());
    }

    public static function provideConditionalHeaders(): iterable
    {
        yield 'If-None-Match: *' => [['HTTP_IF_NONE_MATCH' => '*']];
        yield 'If-None-Match with the ETag of the fragment' => [['HTTP_IF_NONE_MATCH' => 'W/"v1"']];
        yield 'If-Modified-Since in the future' => [['HTTP_IF_MODIFIED_SINCE' => 'Mon, 01 Jan 2124 00:00:00 GMT']];
    }

    public function testEsiCacheRemoveValidationHeadersIfEmbeddedResponses()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());

        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/hey" />',
                'headers' => [
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'ETag' => 'hey',
                    'Last-Modified' => $time->format(\DATE_RFC2822),
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hey!',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('GET', '/', [], [], true);
        $this->assertNull($this->response->getETag());
        $this->assertNull($this->response->getLastModified());
    }

    public function testEsiCacheRemoveValidationHeadersIfEmbeddedResponsesAndHeadRequest()
    {
        $time = \DateTimeImmutable::createFromTimestamp(time());

        $responses = [
            [
                'status' => 200,
                'body' => '<esi:include src="/hey" />',
                'headers' => [
                    'Surrogate-Control' => 'content="ESI/1.0"',
                    'ETag' => 'hey',
                    'Last-Modified' => $time->format(\DATE_RFC2822),
                ],
            ],
            [
                'status' => 200,
                'body' => 'Hey!',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);

        $this->request('HEAD', '/', [], [], true);
        $this->assertSame('', $this->response->getContent());
        $this->assertNull($this->response->getETag());
        $this->assertNull($this->response->getLastModified());
    }

    public function testDoesNotCacheOptionsRequest()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=60'], 'get');
        $this->request('GET', '/');
        $this->assertHttpKernelIsCalled();

        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=60'], 'options');
        $this->request('OPTIONS', '/');
        $this->assertHttpKernelIsCalled();

        $this->request('GET', '/');
        $this->assertHttpKernelIsNotCalled();
        $this->assertSame('get', $this->response->getContent());
    }

    public function testUsesOriginalRequestForSurrogate()
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $store = $this->createStub(StoreInterface::class);

        $kernel
            ->expects($this->exactly(2))
            ->method('handle')
            ->willReturnCallback(function (Request $request) {
                $this->assertSame('127.0.0.1', $request->server->get('REMOTE_ADDR'));

                return new Response();
            });

        $cache = new HttpCache($kernel,
            $store,
            new Esi()
        );

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '10.0.0.1');

        // Main request
        $cache->handle($request, HttpKernelInterface::MAIN_REQUEST);

        // Main request was now modified by HttpCache
        // The surrogate will ask for the request using $this->cache->getRequest()
        // which MUST return the original request so the surrogate
        // can actually behave like a reverse proxy like e.g. Varnish would.
        $this->assertSame('10.0.0.1', $cache->getRequest()->getClientIp());
        $this->assertSame('10.0.0.1', $cache->getRequest()->server->get('REMOTE_ADDR'));

        // Surrogate request
        $cache->handle($request, HttpKernelInterface::SUB_REQUEST);
    }

    public function testDoesNotServeTheTagsOfAnotherSurrogateToClientsWithoutItsCapability()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=60'], '', static function ($request, $response) {
            $ssi = new Ssi();
            $response->setContent($ssi->hasSurrogateCapability($request) ? $ssi->renderIncludeTag('/foo') : 'Inlined');
            $ssi->addSurrogateControl($response);
        });

        $this->request('GET', '/', [], [], true, ['Surrogate-Capability' => 'client="SSI/1.0"']);
        $this->assertSame('<!--#include virtual="/foo" -->', $this->response->getContent());
        $this->assertSame(['Surrogate-Capability'], $this->response->getVary());
        $this->assertTraceContains('store');

        $this->request('GET', '/', [], [], true, ['Surrogate-Capability' => 'client="SSI/1.0"']);
        $this->assertHttpKernelIsNotCalled();
        $this->assertSame('<!--#include virtual="/foo" -->', $this->response->getContent());

        $this->request('GET', '/', [], [], true);
        $this->assertHttpKernelIsCalled();
        $this->assertSame('Inlined', $this->response->getContent());
        $this->assertFalse($this->response->hasVary());
    }

    public function testDoesNotVaryOnTheCapabilityOfItsOwnSurrogate()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=60'], '', static function ($request, $response) {
            $response->setContent('Hello <!--esi foo -->');
            $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
        });

        $this->request('GET', '/', [], [], true);

        $this->assertFalse($this->response->hasVary());
        $this->assertFalse($this->response->headers->has('Surrogate-Control'));
    }

    public function testStaleIfErrorMustNotResetLifetime()
    {
        // Make sure we don't accidentally treat the response as fresh (revalidated) again
        // when stale-if-error handling kicks in.

        $responses = [
            [
                'status' => 200,
                'body' => 'OK',
                // This is cacheable and can be used in stale-if-error cases:
                'headers' => ['Cache-Control' => 'public, max-age=10', 'ETag' => 'some-etag'],
            ],
            [
                'status' => 500,
                'body' => 'FAIL',
                'headers' => [],
            ],
            [
                'status' => 500,
                'body' => 'FAIL',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);
        $this->cacheConfig['stale_if_error'] = 10;

        $this->request('GET', '/'); // warm cache

        sleep(15); // now the entry is stale, but still within the grace period (10s max-age + 10s stale-if-error)

        $this->request('GET', '/'); // hit backend error
        $this->assertEquals(200, $this->response->getStatusCode()); // stale-if-error saved the day
        $this->assertEquals(15, $this->response->getAge());

        sleep(10); // now we're outside the grace period

        $this->request('GET', '/'); // hit backend error
        $this->assertEquals(500, $this->response->getStatusCode()); // fail
    }

    #[DataProvider('provideFreshnessHeaders')]
    public function testInvalidatedResponseIsNotServedStaleIfErrorAfterTheGracePeriod(array $freshnessHeaders)
    {
        $this->setNextResponses([
            ['status' => 200, 'body' => 'OK', 'headers' => $freshnessHeaders],
            ['status' => 200, 'body' => '', 'headers' => []],
            ['status' => 500, 'body' => 'FAIL', 'headers' => []],
        ]);
        $this->cacheConfig['stale_if_error'] = 1;

        $this->request('GET', '/'); // warm cache
        $this->request('POST', '/');
        $this->assertTraceContains('invalidate');

        sleep(2); // the entry is stale since the POST, for longer than the grace period

        $this->request('GET', '/'); // hit backend error
        $this->assertEquals(500, $this->response->getStatusCode());
    }

    public static function provideFreshnessHeaders(): iterable
    {
        yield 'max-age' => [['Cache-Control' => 'public, max-age=60']];
        yield 'Expires' => [['Cache-Control' => 'public', 'Expires' => gmdate('D, d M Y H:i:s', time() + 60).' GMT']];
    }

    public function testInvalidatedResponseIsFreshAgainOnceRevalidated()
    {
        $this->setNextResponses([
            ['status' => 200, 'body' => 'OK', 'headers' => ['Cache-Control' => 'public, max-age=60', 'ETag' => '"v1"']],
            ['status' => 200, 'body' => '', 'headers' => []],
            ['status' => 304, 'body' => '', 'headers' => ['Cache-Control' => 'public, max-age=60', 'ETag' => '"v1"']],
        ]);

        $this->request('GET', '/'); // warm cache
        $this->request('POST', '/');
        $this->assertTraceContains('invalidate');

        $this->request('GET', '/'); // revalidated with a 304
        $this->assertEquals('OK', $this->response->getContent());
        $this->assertTrue($this->response->isFresh());
    }

    #[DataProvider('getResponseDataThatMayBeServedStaleIfError')]
    public function testResponsesThatMayBeUsedStaleIfError($responseHeaders, $sleepBetweenRequests = null)
    {
        $responses = [
            [
                'status' => 200,
                'body' => 'OK',
                'headers' => $responseHeaders,
            ],
            [
                'status' => 500,
                'body' => 'FAIL',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);
        $this->cacheConfig['stale_if_error'] = 10; // after stale, may be served for 10s

        $this->request('GET', '/'); // warm cache

        if ($sleepBetweenRequests) {
            sleep($sleepBetweenRequests);
        }

        $this->request('GET', '/'); // hit backend error

        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('OK', $this->response->getContent());
        $this->assertTraceContains('stale-if-error');
    }

    public static function getResponseDataThatMayBeServedStaleIfError()
    {
        // All data sets assume that a 10s stale-if-error grace period has been configured
        yield 'public, max-age expired' => [['Cache-Control' => 'public, max-age=60'], 65];
        yield 'public, validateable with ETag, no TTL' => [['Cache-Control' => 'public', 'ETag' => 'some-etag'], 5];
        yield 'public, validateable with Last-Modified, no TTL' => [['Cache-Control' => 'public', 'Last-Modified' => 'yesterday'], 5];
        yield 'public, s-maxage will be served stale-if-error, even if the RFC mandates otherwise' => [['Cache-Control' => 'public, s-maxage=20'], 25];
    }

    #[DataProvider('getResponseDataThatMustNotBeServedStaleIfError')]
    public function testResponsesThatMustNotBeUsedStaleIfError($responseHeaders, $sleepBetweenRequests = null)
    {
        $responses = [
            [
                'status' => 200,
                'body' => 'OK',
                'headers' => $responseHeaders,
            ],
            [
                'status' => 500,
                'body' => 'FAIL',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);
        $this->cacheConfig['stale_if_error'] = 10; // after stale, may be served for 10s
        $this->cacheConfig['strict_smaxage'] = true; // full RFC compliance for this feature

        $this->request('GET', '/'); // warm cache

        if ($sleepBetweenRequests) {
            sleep($sleepBetweenRequests);
        }

        $this->request('GET', '/'); // hit backend error

        $this->assertEquals(500, $this->response->getStatusCode());
    }

    public function testSkipsConfiguredResponseHeadersForStore()
    {
        $storeMock = $this->createMock(StoreInterface::class);
        $storeMock
            ->expects($this->once())
            ->method('write')
            ->with(
                $this->isInstanceOf(Request::class),
                $this->callback(function (Response $response) {
                    $this->assertFalse($response->headers->has('Set-Cookie'));
                    $this->assertFalse($response->headers->has('Another-One-To-Skip'));
                    $this->assertTrue($response->headers->has('Cache-Control'));
                    $this->assertTrue($response->headers->has('Another-One-To-Keep'));

                    return true;
                })
            );

        $this->setNextResponse(200, [
            'Cache-Control' => 'public, s-maxage=20',
            'Set-Cookie' => 'foobar=value; path=/',
            'Another-One-To-Skip' => 'foobar',
            'Another-One-To-Keep' => 'foobar',
        ]);

        $httpCache = new HttpCache($this->kernel, $storeMock, null, [
            'skip_response_headers' => ['Set-Cookie', 'Another-One-To-Skip', 'I-do-Not-Exist'],
        ]);

        $response = $httpCache->handle(Request::create('/'));

        $this->assertSame('foobar=value; path=/', $response->headers->get('Set-Cookie'));
        $this->assertSame('foobar', $response->headers->get('Another-One-To-Skip'));
        $this->assertSame('foobar', $response->headers->get('Another-One-To-Keep'));
        $this->assertFalse($response->headers->has('I-do-Not-Exist'));
    }

    public static function getResponseDataThatMustNotBeServedStaleIfError()
    {
        // All data sets assume that a 10s stale-if-error grace period has been configured
        yield 'public, no TTL but beyond grace period' => [['Cache-Control' => 'public'], 15];
        yield 'public, validateable with ETag, no TTL but beyond grace period' => [['Cache-Control' => 'public', 'ETag' => 'some-etag'], 15];
        yield 'public, validateable with Last-Modified, no TTL but beyond grace period' => [['Cache-Control' => 'public', 'Last-Modified' => 'yesterday'], 15];
        yield 'public, stale beyond grace period' => [['Cache-Control' => 'public, max-age=10'], 30];

        // Cache-control values that prohibit serving stale responses or responses without positive validation -
        // see https://tools.ietf.org/html/rfc7234#section-4.2.4 and
        // https://tools.ietf.org/html/rfc7234#section-5.2.2
        yield 'no-cache requires positive validation' => [['Cache-Control' => 'public, no-cache', 'ETag' => 'some-etag']];
        yield 'no-cache requires positive validation, even if fresh' => [['Cache-Control' => 'public, no-cache, max-age=10']];
        yield 'must-revalidate requires positive validation once stale' => [['Cache-Control' => 'public, max-age=10, must-revalidate'], 15];
        yield 'proxy-revalidate requires positive validation once stale' => [['Cache-Control' => 'public, max-age=10, proxy-revalidate'], 15];
    }

    public function testStaleIfErrorWhenStrictSmaxageDisabled()
    {
        $responses = [
            [
                'status' => 200,
                'body' => 'OK',
                'headers' => ['Cache-Control' => 'public, s-maxage=20'],
            ],
            [
                'status' => 500,
                'body' => 'FAIL',
                'headers' => [],
            ],
        ];

        $this->setNextResponses($responses);
        $this->cacheConfig['stale_if_error'] = 10;
        $this->cacheConfig['strict_smaxage'] = false;

        $this->request('GET', '/'); // warm cache
        sleep(25);
        $this->request('GET', '/'); // hit backend error

        $this->assertEquals(200, $this->response->getStatusCode());
        $this->assertEquals('OK', $this->response->getContent());
        $this->assertTraceContains('stale-if-error');
    }

    public function testCacheStatusHeaderIsNotAddedByDefault()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10']);
        $this->request('GET', '/');

        $this->assertFalse($this->response->headers->has('Cache-Status'));
    }

    public function testCacheStatusHeaderOnMissAndHit()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10']);

        $this->request('GET', '/');
        $this->assertSame('Symfony; fwd=miss; stored', $this->response->headers->get('Cache-Status'));

        $this->request('GET', '/');
        $this->assertMatchesRegularExpression('/^Symfony; hit; ttl=(9|10)$/', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderReportsANegativeTtlOnAStaleHit()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->cacheConfig['stale_while_revalidate'] = 10;

        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=5', 'Last-Modified' => 'some while ago'], 'Old response');
        $this->request('GET', '/'); // warm the cache

        // lock the cache so that the next request serves the stale entry while another process revalidates
        $this->store->lock(Request::create('/', 'GET'));
        sleep(10);

        $this->store = $this->createStore(); // another store instance, which does not hold the lock
        $this->request('GET', '/');

        $this->assertTraceContains('stale-while-revalidate');
        $this->assertSame('Symfony; hit; ttl=-5', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderOnRevalidation()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) {
            $response->headers->set('Cache-Control', 'public');
            $response->headers->set('ETag', '"12345"');
            if ($response->getETag() == $request->headers->get('IF_NONE_MATCH')) {
                $response->setStatusCode(304);
                $response->setContent('');
            }
        });

        $this->request('GET', '/');
        $this->assertSame('Symfony; fwd=miss; stored', $this->response->headers->get('Cache-Status'));

        $this->request('GET', '/');
        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertSame('Symfony; fwd=stale; fwd-status=304; stored', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderOnHeadRevalidation()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->setNextResponse(200, [], 'Hello World', static function ($request, $response) {
            $response->headers->set('Cache-Control', 'public');
            $response->headers->set('ETag', '"12345"');
            if ($response->getETag() == $request->headers->get('IF_NONE_MATCH')) {
                $response->setStatusCode(304);
                $response->setContent('');
            }
        });

        $this->request('HEAD', '/');
        $this->assertSame('Symfony; fwd=miss; stored', $this->response->headers->get('Cache-Status'));

        $this->request('HEAD', '/');
        $this->assertSame('Symfony; fwd=stale; fwd-status=304; stored', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderOnStaleIfError()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->setNextResponses([
            ['status' => 200, 'body' => 'OK', 'headers' => ['Cache-Control' => 'public, max-age=0', 'ETag' => '"some-etag"']],
            ['status' => 500, 'body' => 'FAIL', 'headers' => []],
        ]);

        $this->request('GET', '/');
        $this->request('GET', '/');

        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertTraceContains('stale-if-error');
        $this->assertSame('Symfony; fwd=stale; fwd-status=500; stored', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderOnNonCacheableMethodAndReload()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->cacheConfig['allow_reload'] = true;
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10']);

        $this->request('POST', '/');
        $this->assertSame('Symfony; fwd=method', $this->response->headers->get('Cache-Status'));

        $this->request('GET', '/', [], [], false, ['Cache-Control' => 'no-cache']);
        $this->assertSame('Symfony; fwd=request; stored', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderOnBypass()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10']);

        $this->request('GET', '/', [], [], false, ['Expect' => '100-continue']);

        $this->assertSame('Symfony; fwd=bypass', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderIsNotAddedWhenTheCacheGeneratesTheResponse()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Skips on windows to avoid permissions issues.');
        }

        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->cacheConfig['stale_while_revalidate'] = 0;

        $this->setNextResponse(200, ['Cache-Control' => 'public, s-maxage=5', 'Last-Modified' => 'some while ago'], 'Old response');
        $this->request('GET', '/'); // warm the cache

        // lock the cache and never release it, so that waiting for the backend times out
        $this->store->lock(Request::create('/', 'GET'));
        sleep(10);

        $this->store = $this->createStore(); // another store instance, which does not hold the lock
        $this->request('GET', '/');

        $this->assertSame(503, $this->response->getStatusCode());
        $this->assertFalse($this->response->headers->has('Cache-Status'));
    }

    public function testCacheStatusHeaderQuotesTheCacheIdentifier()
    {
        $this->cacheConfig['cache_status'] = 'My CDN';
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10']);

        $this->request('GET', '/');

        $this->assertSame('"My CDN"; fwd=miss; stored', $this->response->headers->get('Cache-Status'));
    }

    public function testCacheStatusHeaderIsAppendedToTheBackendOne()
    {
        $this->cacheConfig['cache_status'] = 'Symfony';
        $this->setNextResponse(200, ['Cache-Status' => 'Origin; hit']);

        $this->request('GET', '/');

        $this->assertSame(['Origin; hit', 'Symfony; fwd=miss'], $this->response->headers->all('Cache-Status'));
    }

    public function testTraceHeaderNameCanBeChanged()
    {
        $this->cacheConfig['trace_header'] = 'X-My-Header';
        $this->setNextResponse();
        $this->request('GET', '/');

        $this->assertTrue($this->response->headers->has('X-My-Header'));
    }

    public function testTraceLevelDefaultsToFullIfDebug()
    {
        $this->setNextResponse();
        $this->request('GET', '/');

        $this->assertTrue($this->response->headers->has('X-Symfony-Cache'));
        $this->assertEquals('GET /: miss', $this->response->headers->get('X-Symfony-Cache'));
    }

    public function testTraceLevelDefaultsToNoneIfNotDebug()
    {
        $this->cacheConfig['debug'] = false;
        $this->setNextResponse();
        $this->request('GET', '/');

        $this->assertFalse($this->response->headers->has('X-Symfony-Cache'));
    }

    public function testTraceLevelShort()
    {
        $this->cacheConfig['trace_level'] = 'short';

        $this->setNextResponse();
        $this->request('GET', '/');

        $this->assertTrue($this->response->headers->has('X-Symfony-Cache'));
        $this->assertEquals('miss', $this->response->headers->get('X-Symfony-Cache'));
    }

    public function testQueryMethodIsCacheable()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10000'], 'Query result', function (Request $request) {
            $this->assertSame('QUERY', $request->getMethod());

            return '{"query": "users"}' === $request->getContent();
        });

        $this->kernel->reset();
        $this->store = $this->createStore();
        $this->cacheConfig['debug'] = true;
        $this->cache = new HttpCache($this->kernel, $this->store, null, $this->cacheConfig);

        $request1 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}');
        $this->response = $this->cache->handle($request1, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');
        $this->assertSame('Query result', $this->response->getContent());

        $request2 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}');
        $this->response = $this->cache->handle($request2, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertTrue($this->response->headers->has('Age'));
        $this->assertSame('Query result', $this->response->getContent());
    }

    public function testQueryMethodDifferentBodiesCreateDifferentCacheEntries()
    {
        $this->setNextResponses([
            [
                'status' => 200,
                'body' => 'Users result',
                'headers' => ['Cache-Control' => 'public, max-age=10000'],
            ],
            [
                'status' => 200,
                'body' => 'Posts result',
                'headers' => ['Cache-Control' => 'public, max-age=10000'],
            ],
        ]);

        $this->store = $this->createStore();
        $this->cacheConfig['debug'] = true;
        $this->cache = new HttpCache($this->kernel, $this->store, null, $this->cacheConfig);

        $request1 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}');
        $this->response = $this->cache->handle($request1, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame('Users result', $this->response->getContent());
        $this->assertTraceContains('miss');

        $request2 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "posts"}');
        $this->response = $this->cache->handle($request2, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame('Posts result', $this->response->getContent());
        $this->assertTraceContains('miss');

        $request3 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}');
        $this->response = $this->cache->handle($request3, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame('Users result', $this->response->getContent());
        $this->assertTrue($this->response->headers->has('Age'));
    }

    public function testQueryMethodWithEmptyBodyIsCacheable()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10000'], 'Empty query result');
        $this->kernel->reset();
        $this->store = $this->createStore();
        $this->cacheConfig['debug'] = true;
        $this->cache = new HttpCache($this->kernel, $this->store, null, $this->cacheConfig);

        $request1 = Request::create('/', 'QUERY', [], [], [], [], '');
        $this->response = $this->cache->handle($request1, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertTraceContains('miss');

        $request2 = Request::create('/', 'QUERY', [], [], [], [], '');
        $this->response = $this->cache->handle($request2, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertSame(200, $this->response->getStatusCode());
        $this->assertTrue($this->response->headers->has('Age'));
    }

    #[DataProvider('provideQueryRequestsWithAParsedBody')]
    public function testQueryMethodWithAParsedBodyIsNotCached(string $method, array $parameters, array $files, array $server)
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10000'], '', static function (Request $request, Response $response) {
            $response->setContent(json_encode($request->getPayload()->all()));
        });
        $this->store = $this->createStore();
        $this->cacheConfig['debug'] = true;
        $this->cache = new HttpCache($this->kernel, $this->store, null, $this->cacheConfig);

        // PHP parses multipart/form-data bodies and leaves no raw content
        $request = Request::create('/', $method, $parameters, [], $files, $server + ['CONTENT_TYPE' => 'multipart/form-data; boundary=b'], '');
        $this->response = $this->cache->handle($request, HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('pass');
        $this->assertTraceNotContains('store');

        $this->kernel->reset();
        $this->response = $this->cache->handle(Request::create('/', 'QUERY', [], [], [], [], ''), HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('miss');
        $this->assertSame('[]', $this->response->getContent());
    }

    public static function provideQueryRequestsWithAParsedBody(): iterable
    {
        yield 'fields' => ['QUERY', ['q' => 'foo'], [], []];
        yield 'files' => ['QUERY', [], ['q' => ['name' => 'q.txt', 'type' => 'text/plain', 'tmp_name' => __FILE__, 'error' => \UPLOAD_ERR_OK, 'size' => 1]], []];
        yield 'POST overridden to QUERY' => ['POST', ['q' => 'foo'], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'QUERY']];
    }

    public function testQueryMethodIsNotCachedWhenTheStoreMayIgnoreTheBody()
    {
        $this->setNextResponse(200, ['Cache-Control' => 'public, max-age=10000'], 'Query result');
        $this->kernel->reset();
        $store = $this->createMock(StoreInterface::class);
        $store->expects($this->never())->method('lookup');
        $store->expects($this->never())->method('write');
        $this->cacheConfig['debug'] = true;
        $this->cache = new HttpCache($this->kernel, $store, null, $this->cacheConfig);

        $this->response = $this->cache->handle(Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}'), HttpKernelInterface::MAIN_REQUEST, $this->catch);

        $this->assertHttpKernelIsCalled();
        $this->assertTraceContains('pass');
        $this->assertSame('Query result', $this->response->getContent());
    }
}

class TestKernel implements HttpKernelInterface
{
    public bool $terminateCalled = false;

    public function terminate(Request $request, Response $response)
    {
        $this->terminateCalled = true;
    }

    public function handle(Request $request, $type = self::MAIN_REQUEST, $catch = true): Response
    {
    }
}
