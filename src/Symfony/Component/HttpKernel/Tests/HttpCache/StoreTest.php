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

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\HttpKernel\Tests\Fixtures\WakingPayload;

class StoreTest extends TestCase
{
    protected Request $request;
    protected Response $response;
    protected Store $store;

    protected function setUp(): void
    {
        $this->request = Request::create('/');
        $this->response = new Response('hello world', 200, []);

        HttpCacheTestCase::clearDirectory(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));

        $this->store = new Store(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));
    }

    protected function tearDown(): void
    {
        HttpCacheTestCase::clearDirectory(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));
    }

    public function testReadsAnEmptyArrayWithReadWhenNothingCachedAtKey()
    {
        $this->assertSame([], $this->getStoreMetadata('/nothing'));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAForkedStoreOnlyCleansUpItsOwnLocks()
    {
        $observer = new Store(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));
        $childRequest = Request::create('/child');
        $this->assertTrue($this->store->lock($this->request));

        if (0 === $pid = pcntl_fork()) {
            if (true === $this->store->lock($this->request) || $this->store->unlock($this->request)) {
                exit(1);
            }
            if (true !== $this->store->lock($childRequest) || !$observer->isLocked($childRequest)) {
                exit(2);
            }
            $this->store->cleanup();

            exit(!$observer->isLocked($childRequest) && $observer->isLocked($this->request) ? 0 : 3);
        }

        $this->assertGreaterThan(0, $pid);
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertTrue($observer->isLocked($this->request));
        $this->assertTrue($this->store->unlock($this->request));
        $this->assertFalse($observer->isLocked($this->request));
    }

    public function testUnlockFileThatDoesExist()
    {
        $this->storeSimpleEntry();
        $this->store->lock($this->request);

        $this->assertTrue($this->store->unlock($this->request));
    }

    public function testUnlockFileThatDoesNotExist()
    {
        $this->assertFalse($this->store->unlock($this->request));
    }

    public function testRemovesEntriesForKeyWithPurge()
    {
        $request = Request::create('/foo');
        $this->store->write($request, new Response('foo'));

        $metadata = $this->getStoreMetadata($request);
        $this->assertNotEmpty($metadata);

        $this->assertTrue($this->store->purge('/foo'));
        $this->assertSame([], $this->getStoreMetadata($request));

        // cached content should be kept after purging
        $path = $this->store->getPath($metadata[0][1]['x-content-digest'][0]);
        $this->assertTrue(is_file($path));

        $this->assertFalse($this->store->purge('/bar'));
    }

    public function testClearRemovesAllEntries()
    {
        $request1 = Request::create('/foo');
        $request2 = Request::create('https://example.com/bar');
        $this->store->write($request1, new Response('foo'));
        $this->store->write($request2, new Response('bar'));

        $this->store->clear();

        $this->assertNull($this->store->lookup($request1));
        $this->assertNull($this->store->lookup($request2));
        $this->assertSame(['.', '..'], scandir(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__)));
    }

    public function testStoreIsUsableAfterClear()
    {
        $this->storeSimpleEntry();

        $this->store->clear();

        $this->assertNull($this->store->lookup($this->request));

        $this->storeSimpleEntry();

        $this->assertStringEqualsFile($this->store->lookup($this->request)->headers->get('X-Body-File'), 'test');
    }

    public function testClearReleasesLocks()
    {
        $this->storeSimpleEntry();
        $this->assertTrue($this->store->lock($this->request));

        $this->store->clear();

        $this->assertFalse($this->store->isLocked($this->request));
        $this->assertFalse($this->store->unlock($this->request));
        $this->assertTrue((new Store(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__)))->lock($this->request));
    }

    public function testClearWhenTheRootDirectoryIsMissing()
    {
        HttpCacheTestCase::clearDirectory(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));
        rmdir(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));

        $this->store->clear();

        $this->storeSimpleEntry();

        $this->assertStringEqualsFile($this->store->lookup($this->request)->headers->get('X-Body-File'), 'test');
    }

    public function testStoresACacheEntry()
    {
        $cacheKey = $this->storeSimpleEntry();

        $this->assertNotEmpty($this->getStoreMetadata($cacheKey));
    }

    public function testSetsTheXContentDigestResponseHeaderBeforeStoring()
    {
        $cacheKey = $this->storeSimpleEntry();
        $entries = $this->getStoreMetadata($cacheKey);
        [, $res] = $entries[0];

        $this->assertEquals('en9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', $res['x-content-digest'][0]);
    }

    public function testDoesNotTrustXContentDigestFromUpstream()
    {
        $response = new Response('test', 200, ['X-Content-Digest' => 'untrusted-from-elsewhere']);

        $cacheKey = $this->store->write($this->request, $response);
        $entries = $this->getStoreMetadata($cacheKey);
        [, $res] = $entries[0];

        $this->assertEquals('en9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', $res['x-content-digest'][0]);
        $this->assertEquals('en9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', $response->headers->get('X-Content-Digest'));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPartialWriteOfNumericContentFails()
    {
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, \POSIX_RLIMIT_INFINITY)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to store the entity.');

        try {
            $this->store->write($this->request, new Response(str_repeat('0', 131072)));
        } finally {
            posix_setrlimit(\POSIX_RLIMIT_FSIZE, \POSIX_RLIMIT_INFINITY, \POSIX_RLIMIT_INFINITY);
        }
    }

    public function testWritesResponseEvenIfXContentDigestIsPresent()
    {
        // Prime the store
        $this->store->write($this->request, new Response('test', 200, ['X-Content-Digest' => 'untrusted-from-elsewhere']));

        $response = $this->store->lookup($this->request);
        $this->assertNotNull($response);
    }

    public function testDoesNotShareTheBodyOfResponsesWithTheSameXxh128Hash()
    {
        $body1 = "\xb8\xfe\x6c\x39\1\0\0\0".str_repeat('-', 56)."\x7c\x01\x81\x2c\2\0\0\0".str_repeat('-', 184);
        $body2 = "\xb8\xfe\x6c\x39\2\0\0\0".str_repeat('-', 56)."\x7c\x01\x81\x2c\1\0\0\0".str_repeat('-', 184);
        $this->assertSame(hash('xxh128', $body1), hash('xxh128', $body2));

        $request1 = Request::create('/first');
        $request2 = Request::create('/second');
        $this->store->write($request1, new Response($body1, 200, ['Cache-Control' => 'max-age=420']));
        $this->store->write($request2, new Response($body2, 200, ['Cache-Control' => 'max-age=420']));

        $this->assertStringEqualsFile($this->store->lookup($request1)->headers->get('X-Body-File'), $body1);
        $this->assertStringEqualsFile($this->store->lookup($request2)->headers->get('X-Body-File'), $body2);
    }

    public function testWritingARestoredResponseDoesNotCorruptCache()
    {
        /*
         * This covers the regression reported in https://github.com/symfony/symfony/issues/37174.
         *
         * A restored response does *not* load the body, but only keep the file path in a special X-Body-File
         * header. For reasons (?), the file path was also used as the restored response body.
         * It would be up to others (HttpCache...?) to honor this header and actually load the response content
         * from there.
         *
         * When a restored response was stored again, the Store itself would ignore the header. In the first
         * step, this would compute a new Content Digest based on the file path in the restored response body;
         * this is covered by "Checkpoint 1" below. But, since the X-Body-File header was left untouched (Checkpoint 2), downstream
         * code (HttpCache...) would not immediately notice.
         *
         * Only upon performing the lookup for a second time, we'd get a Response where the (wrong) Content Digest
         * is also reflected in the X-Body-File header, this time also producing wrong content when the downstream
         * evaluates it.
         */
        $this->store->write($this->request, $this->response);
        $digest = $this->response->headers->get('X-Content-Digest');
        $path = $this->getStorePath($digest);

        $response = $this->store->lookup($this->request);
        $this->store->write($this->request, $response);
        $this->assertEquals($digest, $response->headers->get('X-Content-Digest')); // Checkpoint 1
        $this->assertEquals($path, $response->headers->get('X-Body-File')); // Checkpoint 2

        $response = $this->store->lookup($this->request);
        $this->assertEquals($digest, $response->headers->get('X-Content-Digest'));
        $this->assertEquals($path, $response->headers->get('X-Body-File'));
    }

    public function testFindsAStoredEntryWithLookup()
    {
        $this->storeSimpleEntry();
        $response = $this->store->lookup($this->request);

        $this->assertNotNull($response);
        $this->assertInstanceOf(Response::class, $response);
    }

    public function testDoesNotFindAnEntryWithLookupWhenNoneExists()
    {
        $request = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);

        $this->assertNull($this->store->lookup($request));
    }

    public function testCanonizesUrlsForCacheKeys()
    {
        $this->storeSimpleEntry($path = '/test?x=y&p=q');
        $hitsReq = Request::create($path);
        $missReq = Request::create('/test?p=x');

        $this->assertNotNull($this->store->lookup($hitsReq));
        $this->assertNull($this->store->lookup($missReq));
    }

    public function testDoesNotFindAnEntryWithLookupWhenTheBodyDoesNotExist()
    {
        $this->storeSimpleEntry();
        $this->assertNotNull($this->response->headers->get('X-Content-Digest'));
        $path = $this->getStorePath($this->response->headers->get('X-Content-Digest'));
        @unlink($path);
        $this->assertNull($this->store->lookup($this->request));
    }

    public function testRestoresResponseHeadersProperlyWithLookup()
    {
        $this->storeSimpleEntry();
        $response = $this->store->lookup($this->request);

        $this->assertEquals($response->headers->all(), array_merge(['content-length' => 4, 'x-body-file' => [$this->getStorePath($response->headers->get('X-Content-Digest'))]], $this->response->headers->all()));
    }

    public function testRestoresResponseContentFromEntityStoreWithLookup()
    {
        $this->storeSimpleEntry();
        $response = $this->store->lookup($this->request);
        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test')), $response->headers->get('X-Body-File'));
    }

    public function testInvalidatesMetaAndEntityStoreEntriesWithInvalidate()
    {
        $this->storeSimpleEntry();
        $this->store->invalidate($this->request);
        $response = $this->store->lookup($this->request);
        $this->assertInstanceOf(Response::class, $response);
        $this->assertFalse($response->isFresh());
    }

    public function testSucceedsQuietlyWhenInvalidateCalledWithNoMatchingEntries()
    {
        $req = Request::create('/test');
        $this->store->invalidate($req);
        $this->assertNull($this->store->lookup($this->request));
    }

    public function testDoesNotReturnEntriesThatVaryWithLookup()
    {
        $req1 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);
        $req2 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Bling', 'HTTP_BAR' => 'Bam']);
        $res = new Response('test', 200, ['Vary' => 'Foo Bar']);
        $this->store->write($req1, $res);

        $this->assertNull($this->store->lookup($req2));
    }

    public function testDoesNotReturnEntriesThatSlightlyVaryWithLookup()
    {
        $req1 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);
        $req2 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bam']);
        $res = new Response('test', 200, ['Vary' => ['Foo', 'Bar']]);
        $this->store->write($req1, $res);

        $this->assertNull($this->store->lookup($req2));
    }

    public function testDoesNotStoreResponsesThatVaryOnEverything()
    {
        $request = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo']);

        foreach (['*', 'Foo, *', ['Foo', '*']] as $vary) {
            $key = $this->store->write($request, new Response('test', 200, ['Cache-Control' => 's-maxage=420', 'Vary' => $vary]));

            $this->assertSame([], $this->getStoreMetadata($key));
            $this->assertNull($this->store->lookup($request));
        }
    }

    public function testDoesNotReturnEntriesThatVaryOnEverythingWithLookup()
    {
        $key = $this->storeSimpleEntry();

        $entries = $this->getStoreMetadata($key);
        $entries[0][1]['vary'] = ['*'];
        file_put_contents($this->getStorePath($key), serialize($entries));

        $this->assertNull($this->store->lookup($this->request));
    }

    public function testStoresMultipleResponsesForEachVaryCombination()
    {
        $req1 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);
        $res1 = new Response('test 1', 200, ['Vary' => 'Foo Bar']);
        $key = $this->store->write($req1, $res1);

        $req2 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Bling', 'HTTP_BAR' => 'Bam']);
        $res2 = new Response('test 2', 200, ['Vary' => 'Foo Bar']);
        $this->store->write($req2, $res2);

        $req3 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Baz', 'HTTP_BAR' => 'Boom']);
        $res3 = new Response('test 3', 200, ['Vary' => 'Foo Bar']);
        $this->store->write($req3, $res3);

        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test 3')), $this->store->lookup($req3)->headers->get('X-Body-File'));
        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test 2')), $this->store->lookup($req2)->headers->get('X-Body-File'));
        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test 1')), $this->store->lookup($req1)->headers->get('X-Body-File'));

        $this->assertCount(3, $this->getStoreMetadata($key));
    }

    public function testOverwritesNonVaryingResponseWithStore()
    {
        $req1 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);
        $res1 = new Response('test 1', 200, ['Vary' => 'Foo Bar']);
        $this->store->write($req1, $res1);
        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test 1')), $this->store->lookup($req1)->headers->get('X-Body-File'));

        $req2 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Bling', 'HTTP_BAR' => 'Bam']);
        $res2 = new Response('test 2', 200, ['Vary' => 'Foo Bar']);
        $this->store->write($req2, $res2);
        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test 2')), $this->store->lookup($req2)->headers->get('X-Body-File'));

        $req3 = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);
        $res3 = new Response('test 3', 200, ['Vary' => 'Foo Bar']);
        $key = $this->store->write($req3, $res3);
        $this->assertEquals($this->getStorePath('en'.hash('sha256', 'test 3')), $this->store->lookup($req3)->headers->get('X-Body-File'));

        $this->assertCount(2, $this->getStoreMetadata($key));
    }

    public function testLocking()
    {
        $req = Request::create('/test', 'get', [], [], [], ['HTTP_FOO' => 'Foo', 'HTTP_BAR' => 'Bar']);
        $this->assertTrue($this->store->lock($req));

        $this->store->lock($req);
        $this->assertTrue($this->store->isLocked($req));

        $this->store->unlock($req);
        $this->assertFalse($this->store->isLocked($req));
    }

    public function testWriteKeepsTheLockHeldByAnotherStore()
    {
        $holder = new Store(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__));
        $this->assertTrue($holder->lock($this->request));

        $this->store->write($this->request, new Response('v1'));
        $this->assertTrue((new Store(sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__)))->isLocked($this->request));

        $holder->write($this->request, new Response('v2'));
        $this->assertSame($this->getStorePath('en'.hash('sha256', 'v2')), $this->store->lookup($this->request)->headers->get('X-Body-File'));
    }

    public function testPurgeHttps()
    {
        $request = Request::create('https://example.com/foo');
        $this->store->write($request, new Response('foo'));

        $this->assertNotEmpty($this->getStoreMetadata($request));

        $this->assertTrue($this->store->purge('https://example.com/foo'));
        $this->assertSame([], $this->getStoreMetadata($request));
    }

    public function testPurgeHttpAndHttps()
    {
        $requestHttp = Request::create('https://example.com/foo');
        $this->store->write($requestHttp, new Response('foo'));

        $requestHttps = Request::create('http://example.com/foo');
        $this->store->write($requestHttps, new Response('foo'));

        $this->assertNotEmpty($this->getStoreMetadata($requestHttp));
        $this->assertNotEmpty($this->getStoreMetadata($requestHttps));

        $this->assertTrue($this->store->purge('http://example.com/foo'));
        $this->assertSame([], $this->getStoreMetadata($requestHttp));
        $this->assertSame([], $this->getStoreMetadata($requestHttps));
    }

    public function testDoesNotStorePrivateHeaders()
    {
        $request = Request::create('https://example.com/foo');
        $response = new Response('foo');
        $response->headers->setCookie(Cookie::fromString('foo=bar'));

        $this->store->write($request, $response);
        $this->assertArrayNotHasKey('set-cookie', $this->getStoreMetadata($request)[0][1]);
        $this->assertNotEmpty($response->headers->getCookies());
    }

    public function testDoesNotStoreResponsesWithUnreadableContent()
    {
        $request = Request::create('https://example.com/file');
        $this->store->write($request, new BinaryFileResponse(__FILE__, 200, ['Cache-Control' => 'max-age=420']));

        $this->assertEmpty($this->getStoreMetadata($request));
        $this->assertNull($this->store->lookup($request));

        $request = Request::create('https://example.com/stream');
        $this->store->write($request, new StreamedResponse(static function () { echo 'foo'; }, 200, ['Cache-Control' => 'max-age=420']));

        $this->assertEmpty($this->getStoreMetadata($request));
        $this->assertNull($this->store->lookup($request));
    }

    public function testDiscardsInvalidBodyEval()
    {
        $request = Request::create('https://example.com/foo');
        $response = new Response('foo', 200, ['X-Body-Eval' => 'SSI']);

        $this->store->write($request, $response);
        $this->assertNull($this->store->lookup($request));

        $request = Request::create('https://example.com/foo');
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24).'b';
        $response = new Response($content, 200, ['X-Body-Eval' => 'SSI']);

        $this->store->write($request, $response);
        $this->assertNull($this->store->lookup($request));
    }

    public function testLoadsBodyEval()
    {
        $request = Request::create('https://example.com/foo');
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24);
        $response = new Response($content, 200, ['X-Body-Eval' => 'SSI']);

        $this->store->write($request, $response);
        $response = $this->store->lookup($request);
        $this->assertSame($content, $response->getContent());
    }

    /**
     * Basic case when the second header has a different value.
     * Both responses should be cached.
     */
    public function testWriteWithMultipleVaryAndCachedAllResponse()
    {
        $req1 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_BAR' => 'bar']);
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24);
        $res1 = new Response($content, 200, ['vary' => ['Foo', 'Bar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req1, $res1);

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content, $responseLook->getContent());

        $req2 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_BAR' => 'foobar']);
        $content2 = str_repeat('b', 24).'a'.str_repeat('b', 24);
        $res2 = new Response($content2, 200, ['vary' => ['Foo', 'Bar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req2, $res2);

        $responseLook = $this->store->lookup($req2);
        $this->assertSame($content2, $responseLook->getContent());

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content, $responseLook->getContent());
    }

    /**
     * Basic case when the second header has the same value on both requests.
     * The last response should be cached.
     */
    public function testWriteWithMultipleVaryAndCachedLastResponse()
    {
        $req1 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_BAR' => 'bar']);
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24);
        $res1 = new Response($content, 200, ['vary' => ['Foo', 'Bar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req1, $res1);

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content, $responseLook->getContent());

        $req2 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_BAR' => 'bar']);
        $content2 = str_repeat('b', 24).'a'.str_repeat('b', 24);
        $res2 = new Response($content2, 200, ['vary' => ['Foo', 'Bar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req2, $res2);

        $responseLook = $this->store->lookup($req2);
        $this->assertSame($content2, $responseLook->getContent());

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content2, $responseLook->getContent());
    }

    /**
     * Case when a vary value has been removed.
     * Both responses should be cached.
     */
    public function testWriteWithChangingVary()
    {
        $req1 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_BAR' => 'bar']);
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24);
        $res1 = new Response($content, 200, ['vary' => ['Foo', 'bar', 'foobar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req1, $res1);

        $req2 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_FOOBAR' => 'bar']);
        $content2 = str_repeat('b', 24).'a'.str_repeat('b', 24);
        $res2 = new Response($content2, 200, ['vary' => ['Foo', 'foobar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req2, $res2);

        $responseLook = $this->store->lookup($req2);
        $this->assertSame($content2, $responseLook->getContent());

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content, $responseLook->getContent());
    }

    /**
     * Case when a vary value has been removed and headers of the new vary list are the same.
     * The last response should be cached.
     */
    public function testWriteWithRemoveVaryAndAllHeadersOnTheList()
    {
        $req1 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_FOOBAR' => 'bar']);
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24);
        $res1 = new Response($content, 200, ['vary' => ['Foo', 'bar', 'foobar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req1, $res1);

        $req2 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_FOOBAR' => 'bar']);
        $content2 = str_repeat('b', 24).'a'.str_repeat('b', 24);
        $res2 = new Response($content2, 200, ['vary' => ['Foo', 'foobar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req2, $res2);

        $responseLook = $this->store->lookup($req2);
        $this->assertSame($content2, $responseLook->getContent());

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content2, $responseLook->getContent());
    }

    /**
     * Case when a vary value has been added and headers of the new vary list are the same.
     * The last response should be cached.
     */
    public function testWriteWithAddingVaryAndAllHeadersOnTheList()
    {
        $req1 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_FOOBAR' => 'bar']);
        $content = str_repeat('a', 24).'b'.str_repeat('a', 24);
        $res1 = new Response($content, 200, ['vary' => ['Foo', 'foobar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req1, $res1);

        $req2 = Request::create('/foo', 'get', [], [], [], ['HTTP_FOO' => 'foo', 'HTTP_BAR' => 'foobar', 'HTTP_FOOBAR' => 'bar']);
        $content2 = str_repeat('b', 24).'a'.str_repeat('b', 24);
        $res2 = new Response($content2, 200, ['vary' => ['Foo', 'bar', 'foobar'], 'X-Body-Eval' => 'SSI']);
        $this->store->write($req2, $res2);

        $responseLook = $this->store->lookup($req2);
        $this->assertSame($content2, $responseLook->getContent());

        $responseLook = $this->store->lookup($req1);
        $this->assertSame($content, $responseLook->getContent());
    }

    public function testMetadataIsReadWithoutInstantiatingObjects()
    {
        WakingPayload::reset();

        $key = $this->store->write($this->request, $this->response);

        // the metadata file holds scalars and plain arrays; an attacker who can write to the cache directory must not be able to have an object built out of it
        file_put_contents($this->getStorePath($key), serialize([[['payload' => new WakingPayload()], []]]));

        $metadata = $this->getStoreMetadata($key);

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $metadata[0][0]['payload']);
        $this->assertFalse(WakingPayload::$awoken);
    }

    protected function storeSimpleEntry($path = null, $headers = [])
    {
        $path ??= '/test';

        $this->request = Request::create($path, 'get', [], [], [], $headers);
        $this->response = new Response('test', 200, ['Cache-Control' => 'max-age=420']);

        return $this->store->write($this->request, $this->response);
    }

    protected function getStoreMetadata($key)
    {
        $r = new \ReflectionObject($this->store);
        $m = $r->getMethod('getMetadata');

        if ($key instanceof Request) {
            $m1 = $r->getMethod('getCacheKey');
            $key = $m1->invoke($this->store, $key);
        }

        return $m->invoke($this->store, $key);
    }

    protected function getStorePath($key)
    {
        $r = new \ReflectionObject($this->store);
        $m = $r->getMethod('getPath');

        return $m->invoke($this->store, $key);
    }

    public function testDoesNotKeepRequestsInMemory()
    {
        $request = Request::create('/');
        $this->store->write($request, new Response('test', 200, ['Cache-Control' => 'max-age=420']));
        $this->assertNotNull($this->store->lookup($request));

        $ref = \WeakReference::create($request);
        unset($request);

        $this->assertNull($ref->get());
    }

    public function testQueryMethodCacheKeyIncludesBody()
    {
        $response = new Response('test', 200, ['Cache-Control' => 'max-age=420']);

        $request1 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}');
        $request2 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "posts"}');
        $request3 = Request::create('/', 'QUERY', [], [], [], [], '{"query": "users"}');

        $key1 = $this->store->write($request1, $response);
        $key2 = $this->store->write($request2, $response);
        $key3 = $this->store->write($request3, $response);

        $this->assertNotSame($key1, $key2);
        $this->assertSame($key1, $key3);

        $this->assertNotEmpty($this->getStoreMetadata($key1));
        $this->assertNotEmpty($this->getStoreMetadata($key2));

        $this->assertNotNull($this->store->lookup($request1));
        $this->assertNotNull($this->store->lookup($request2));
        $this->assertNotNull($this->store->lookup($request3));
    }

    public function testQueryMethodCacheKeyIncludesContentType()
    {
        $response = new Response('test', 200, ['Cache-Control' => 'max-age=420']);

        $jsonRequest = Request::create('/', 'QUERY', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"query": "users"}');
        $formRequest = Request::create('/', 'QUERY', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], '{"query": "users"}');

        $this->store->write($formRequest, $response);

        $this->assertNull($this->store->lookup($jsonRequest));
        $this->assertNotNull($this->store->lookup($formRequest));
    }

    public function testQueryMethodCacheKeyDiffersFromGet()
    {
        $response = new Response('test', 200, ['Cache-Control' => 'max-age=420']);

        $getRequest = Request::create('/');
        $queryRequest = Request::create('/', 'QUERY', [], [], [], [], '{"query": "test"}');

        $getKey = $this->store->write($getRequest, $response);
        $queryKey = $this->store->write($queryRequest, $response);

        $this->assertNotSame($getKey, $queryKey);

        $this->assertNotEmpty($this->getStoreMetadata($getKey));
        $this->assertNotEmpty($this->getStoreMetadata($queryKey));

        $this->assertNotNull($this->store->lookup($getRequest));
        $this->assertNotNull($this->store->lookup($queryRequest));
    }

    public function testOtherMethodsCacheKeyIgnoresBody()
    {
        $response1 = new Response('test 1', 200, ['Cache-Control' => 'max-age=420']);
        $response2 = new Response('test 2', 200, ['Cache-Control' => 'max-age=420']);

        $getRequest1 = Request::create('/', 'GET', [], [], [], [], '{"data": "test"}');
        $getRequest2 = Request::create('/', 'GET', [], [], [], [], '{"data": "different"}');

        $key1 = $this->store->write($getRequest1, $response1);
        $key2 = $this->store->write($getRequest2, $response2);

        $this->assertSame($key1, $key2);

        $lookup1 = $this->store->lookup($getRequest1);
        $lookup2 = $this->store->lookup($getRequest2);
        $this->assertNotNull($lookup1);
        $this->assertNotNull($lookup2);

        $this->assertCount(1, $this->getStoreMetadata($key1));
        $this->assertSame($lookup1->getContent(), $lookup2->getContent());
    }

    public function testQueryMethodCacheKeyAvoidsBoundaryCollisions()
    {
        $response = new Response('test', 200, ['Cache-Control' => 'max-age=420']);

        $request1 = Request::create('/api/query', 'QUERY', [], [], [], [], 'test');
        $request2 = Request::create('/api/que', 'QUERY', [], [], [], [], 'rytest');

        $key1 = $this->store->write($request1, $response);
        $key2 = $this->store->write($request2, $response);

        $this->assertNotSame($key1, $key2);

        $this->assertNotEmpty($this->getStoreMetadata($key1));
        $this->assertNotEmpty($this->getStoreMetadata($key2));

        $this->assertNotNull($this->store->lookup($request1));
        $this->assertNotNull($this->store->lookup($request2));
    }
}
