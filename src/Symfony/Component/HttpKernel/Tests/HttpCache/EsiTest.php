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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Esi;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;

class EsiTest extends TestCase
{
    public function testHasSurrogateEsiCapability()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $request->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $this->assertTrue($esi->hasSurrogateCapability($request));

        $request = Request::create('/');
        $request->headers->set('Surrogate-Capability', 'foobar');
        $this->assertFalse($esi->hasSurrogateCapability($request));

        $request = Request::create('/');
        $this->assertFalse($esi->hasSurrogateCapability($request));
    }

    public function testAddSurrogateEsiCapability()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $esi->addSurrogateCapability($request);
        $this->assertEquals('symfony="ESI/1.0"', $request->headers->get('Surrogate-Capability'));

        $esi->addSurrogateCapability($request);
        $this->assertEquals('symfony="ESI/1.0", symfony="ESI/1.0"', $request->headers->get('Surrogate-Capability'));
    }

    public function testAddSurrogateControl()
    {
        $esi = new Esi();

        $response = new Response('foo <esi:include src="" />');
        $esi->addSurrogateControl($response);
        $this->assertEquals('content="ESI/1.0"', $response->headers->get('Surrogate-Control'));

        $response = new Response('foo');
        $esi->addSurrogateControl($response);
        $this->assertEquals('', $response->headers->get('Surrogate-Control'));
    }

    public function testNeedsEsiParsing()
    {
        $esi = new Esi();

        $response = new Response();
        $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
        $this->assertTrue($esi->needsParsing($response));

        $response = new Response();
        $this->assertFalse($esi->needsParsing($response));
    }

    public function testRenderIncludeTag()
    {
        $esi = new Esi();

        $this->assertEquals('<esi:include src="/" onerror="continue" alt="/alt" />', $esi->renderIncludeTag('/', '/alt', true));
        $this->assertEquals('<esi:include src="/" alt="/alt" />', $esi->renderIncludeTag('/', '/alt', false));
        $this->assertEquals('<esi:include src="/" onerror="continue" />', $esi->renderIncludeTag('/'));
        $this->assertEquals('<esi:comment text="some comment" />'."\n".'<esi:include src="/" onerror="continue" alt="/alt" />', $esi->renderIncludeTag('/', '/alt', true, 'some comment'));
    }

    public function testProcessDoesNothingIfContentTypeIsNotHtml()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response();
        $response->headers->set('Content-Type', 'text/plain');
        $this->assertSame($response, $esi->process($request, $response));

        $this->assertFalse($response->headers->has('x-body-eval'));
    }

    public function testMultilineEsiRemoveTagsAreRemoved()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('<esi:remove> <a href="http://www.example.com">www.example.com</a> </esi:remove> Keep this'."<esi:remove>\n <a>www.example.com</a> </esi:remove> And this");
        $this->assertSame($response, $esi->process($request, $response));

        $this->assertEquals(' Keep this And this', substr($response->getContent(), 24, -24));
    }

    public function testCommentTagsAreRemoved()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('<esi:comment text="some comment &gt;" /> Keep this');
        $this->assertSame($response, $esi->process($request, $response));

        $this->assertEquals(' Keep this', substr($response->getContent(), 24, -24));
    }

    public function testProcess()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('foo <esi:comment text="some comment" /><esi:include src="..." alt="alt" onerror="continue" />');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo ', "...\nalt\n1\n", ''], $content);
        $this->assertEquals('ESI', $response->headers->get('x-body-eval'));

        $response = new Response('foo <esi:comment text="some comment" /><esi:include src="foo\'" alt="bar\'" onerror="continue" />');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo ', "foo'\nbar'\n1\n", ''], $content);

        $response = new Response('foo <esi:include src="..." />');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo ', "...\n\n\n", ''], $content);

        $response = new Response('foo <esi:include src="..."></esi:include>');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo ', "...\n\n\n", ''], $content);
    }

    public function testProcessIgnoresTagsInCdataSections()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $cdata = '<![CDATA[<esi:include src="/a" />]]<esi:remove>x</esi:remove>><esi:comment text="b" /></esi:remove>]]>';
        $response = new Response('<r>'.$cdata.'<esi:include src="..." />'.$cdata.'</r>', 200, ['Content-Type' => 'text/xml']);
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', '<r>'.$cdata, "...\n\n\n".$cdata.'</r>', ''], $content);

        $response = new Response('foo <esi:remove>'.$cdata.'</esi:remove><![CDATA[ <esi:include src="..." />', 200, ['Content-Type' => 'application/xhtml+xml']);
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo <![CDATA[ <esi:include src="..." />', ''], $content);

        $response = new Response('<![CDATA[<esi:include src="/a" />]]><esi:include src="..." />', 200, ['Content-Type' => 'text/html']);
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', '<![CDATA[<esi:include src="/a" />]]>', "...\n\n\n", ''], $content);
    }

    public function testProcessIgnoresTagsInComments()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('<p><!-- <esi:include src="/a" /> --><esi:include src="..." /><!--esi <esi:include src="/b" /> --></p>');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', '<p><!-- <esi:include src="/a" /> -->', "...\n\n\n<!--esi ", "/b\n\n\n --></p>", ''], $content);

        $response = new Response('<!-- <![CDATA[ --><esi:include src="..." />]]><![CDATA[ <!-- ]]><esi:include src="..." /> -->');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', '<!-- <![CDATA[ -->', "...\n\n\n]]><![CDATA[ <!-- ]]>", "...\n\n\n -->", ''], $content);

        $response = new Response('foo <esi:remove><!-- </esi:remove> --> bar</esi:remove><!-- <?php echo "<esi:remove>"; ?> --> baz');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo <!-- <?php echo "<esi:remove>"; ?> --> baz', ''], $content);

        $response = new Response('<esi:include src="..." /><!-- <esi:include src="/a" />');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', '', "...\n\n\n<!-- <esi:include src=\"/a\" />", ''], $content);
    }

    public function testProcessEscapesPhpTags()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('<?php <? <% <script language=php>');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', '<?php <? <% <script language=php>', ''], $content);
    }

    public function testProcessLeavesTagsWithoutSrcAsIs()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('foo <esi:include /> <script>var bio = '.json_encode('<esi:include src="/x" />').';</script> <esi:include src="/a" />');
        $this->assertSame($response, $esi->process($request, $response));

        $content = explode(substr($response->getContent(), 0, 24), $response->getContent());
        $this->assertSame(['', 'foo <esi:include /> <script>var bio = "<esi:include src=\\"\\/x\\" \\/>";</script> ', "/a\n\n\n", ''], $content);
    }

    public function testProcessRemoveSurrogateControlHeader()
    {
        $esi = new Esi();

        $request = Request::create('/');
        $response = new Response('foo <esi:include src="..." />');
        $response->headers->set('Surrogate-Control', 'content="ESI/1.0"');
        $this->assertSame($response, $esi->process($request, $response));
        $this->assertEquals('ESI', $response->headers->get('x-body-eval'));

        $response->headers->set('Surrogate-Control', 'no-store, content="ESI/1.0"');
        $this->assertSame($response, $esi->process($request, $response));
        $this->assertEquals('ESI', $response->headers->get('x-body-eval'));
        $this->assertEquals('no-store', $response->headers->get('surrogate-control'));

        $response->headers->set('Surrogate-Control', 'content="ESI/1.0", no-store');
        $this->assertSame($response, $esi->process($request, $response));
        $this->assertEquals('ESI', $response->headers->get('x-body-eval'));
        $this->assertEquals('no-store', $response->headers->get('surrogate-control'));
    }

    public function testHandle()
    {
        $esi = new Esi();
        $cache = $this->getCache(Request::create('/'), new Response('foo'));
        $this->assertEquals('foo', $esi->handle($cache, '/', '/alt', true));
    }

    public function testHandleDoesNotLetTheSubRequestReadTheBodyOfTheMainRequest()
    {
        $esi = new Esi();
        $cache = $this->getMockBuilder(HttpCache::class)->onlyMethods(['getRequest', 'handle'])->disableOriginalConstructor()->getMock();
        $cache->expects($this->atLeastOnce())
            ->method('getRequest')
            ->willReturn(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"foo":"bar"}'));
        $cache->expects($this->once())
            ->method('handle')
            ->willReturnCallback(function (Request $request) use (&$subRequest) {
                $subRequest = $request;

                return new Response('foo');
            });

        $this->assertSame('foo', $esi->handle($cache, '/', '', false));

        // a null content would be read from php://input, which holds the body of the main request
        $content = new \ReflectionProperty(Request::class, 'content');
        $content->setAccessible(true);
        $this->assertSame('', $content->getValue($subRequest));
    }

    public function testHandleWhenResponseIsNot200()
    {
        $this->expectException(\RuntimeException::class);
        $esi = new Esi();
        $response = new Response('foo');
        $response->setStatusCode(404);
        $cache = $this->getCache(Request::create('/'), $response);
        $esi->handle($cache, '/', '/alt', false);
    }

    public function testHandleWhenResponseIsNot200AndErrorsAreIgnored()
    {
        $esi = new Esi();
        $response = new Response('foo');
        $response->setStatusCode(404);
        $cache = $this->getCache(Request::create('/'), $response);
        $this->assertEquals('', $esi->handle($cache, '/', '/alt', true));
    }

    public function testHandleWhenResponseIsNot200AndAltIsPresent()
    {
        $esi = new Esi();
        $response1 = new Response('foo');
        $response1->setStatusCode(404);
        $response2 = new Response('bar');
        $cache = $this->getCache(Request::create('/'), [$response1, $response2]);
        $this->assertEquals('bar', $esi->handle($cache, '/', '/alt', false));
    }

    public function testHandleWhenResponseIsNotModified()
    {
        $esi = new Esi();
        $response = new Response('');
        $response->setStatusCode(304);
        $cache = $this->getCache(Request::create('/'), $response);
        $this->assertEquals('', $esi->handle($cache, '/', '/alt', true));
    }

    public function testHandleStopsAtMaxDepth()
    {
        $esi = new Esi();
        $ignoreErrors = true;
        $cache = $this->getMockBuilder(HttpCache::class)->onlyMethods(['getRequest', 'handle'])->disableOriginalConstructor()->getMock();
        $cache->expects($this->atLeastOnce())
              ->method('getRequest')
              ->willReturn(Request::create('/'))
        ;
        $cache->expects($this->atLeastOnce())
              ->method('handle')
              ->willReturnCallback(function (Request $request) use ($esi, $cache, &$ignoreErrors) {
                  $level = (int) substr($request->getPathInfo(), 1);

                  return new Response($level.(17 > $level ? $esi->handle($cache, '/'.($level + 1), '', $ignoreErrors) : ''));
              })
        ;

        $this->assertSame(implode('', range(1, 15)), $esi->handle($cache, '/1', '', true));

        $ignoreErrors = false;
        try {
            $esi->handle($cache, '/1', '', false);
            $this->fail('An include beyond the maximum depth should fail when errors are not ignored.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Error when rendering "http://localhost/16" (Maximum include depth of 15 reached).', $e->getMessage());
        }

        $ignoreErrors = true;
        $this->assertSame(implode('', range(1, 15)), $esi->handle($cache, '/1', '', true));
    }

    protected function getCache($request, $response)
    {
        $cache = $this->getMockBuilder(HttpCache::class)->onlyMethods(['getRequest', 'handle'])->disableOriginalConstructor()->getMock();
        $cache->expects($this->any())
              ->method('getRequest')
              ->willReturn($request)
        ;
        if (\is_array($response)) {
            $cache->expects($this->any())
                  ->method('handle')
                  ->willReturn(...$response)
            ;
        } else {
            $cache->expects($this->any())
                  ->method('handle')
                  ->willReturn($response)
            ;
        }

        return $cache;
    }
}
