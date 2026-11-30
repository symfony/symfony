<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\Csp\ContentSecurityPolicyHandler;
use Symfony\Bundle\WebProfilerBundle\Csp\NonceGenerator;
use Symfony\Bundle\WebProfilerBundle\EventListener\WebDebugToolbarListener;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\DataCollector\DumpDataCollector;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\HttpKernel\Profiler\ProfilerStorageInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Twig\Environment;

class WebDebugToolbarListenerTest extends TestCase
{
    #[DataProvider('getInjectToolbarTests')]
    public function testInjectToolbar(string $content, string $expected)
    {
        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $m = new \ReflectionMethod($listener, 'injectToolbar');

        $response = new Response($content);

        $m->invoke($listener, $response, Request::create('/'), ['csp_script_nonce' => 'scripto', 'csp_style_nonce' => 'stylo']);
        $this->assertEquals($expected, $response->getContent());
    }

    public static function getInjectToolbarTests()
    {
        return [
            ['<html><head></head><body></body></html>', "<html><head></head><body>\nWDT\n</body></html>"],
            ['<html>
            <head></head>
            <body>
            <textarea><html><head></head><body></body></html></textarea>
            </body>
            </html>', "<html>
            <head></head>
            <body>
            <textarea><html><head></head><body></body></html></textarea>
            \nWDT\n</body>
            </html>"],
        ];
    }

    #[DataProvider('provideApplicationScripts')]
    public function testAjaxInterceptorRunsBeforeApplicationScripts(string $content)
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(function (string $template, array $context): string {
            if ('@WebProfiler/Profiler/ajax_interceptor.html.twig' === $template) {
                $this->assertSame('scripto', $context['csp_script_nonce']);

                return 'AJAX';
            }

            return 'WDT';
        });
        $response = new Response($content);
        $listener = new WebDebugToolbarListener($twig);
        $method = new \ReflectionMethod($listener, 'injectToolbar');
        $method->invoke($listener, $response, Request::create('/'), ['csp_script_nonce' => 'scripto']);

        $this->assertStringContainsString('AJAX<script>app()', $response->getContent());
    }

    public static function provideApplicationScripts(): iterable
    {
        yield 'head' => ['<html><head><script>app()</script></head><body></body></html>'];
        yield 'no head' => ['<html><body><script>app()</script></body></html>'];
        yield 'textarea' => ['<html><body><textarea><script>example()</script></textarea><script>app()</script></body></html>'];
        yield 'comment' => ['<html><head><!-- <script>ignored()</script> --><script>app()</script></head><body></body></html>'];
        yield 'double quoted attribute' => ['<html><head><meta content="before > <script>example()</script>"><script>app()</script></head><body></body></html>'];
        yield 'single quoted attribute' => ["<html><head><meta content='before > <script>example()</script>'><script>app()</script></head><body></body></html>"];
        yield 'title' => ['<html><head><title><script>example()</script></title><script>app()</script></head><body></body></html>'];
        yield 'nested template' => ['<html><head><template><template></template><script>inert()</script></template><script>app()</script></head><body></body></html>'];
        yield 'script in nested template' => ['<html><head><template><script>"</template>"</script></template><script>app()</script></head><body></body></html>'];
        yield 'style' => ['<html><head><style>h1::after { content: "<script>example()</script>"; }</style><script>app()</script></head><body></body></html>'];
        yield 'noscript' => ['<html><head><noscript><script>example()</script></noscript><script>app()</script></head><body></body></html>'];
        yield 'long unquoted attribute' => ['<html><head><meta name="x" content='.str_repeat('a', 50000).'><script>app()</script></head><body></body></html>'];
    }

    #[DataProvider('provideRedirects')]
    public function testHtmlRedirectionIsIntercepted(int $statusCode)
    {
        $response = new Response('Some content', $statusCode);
        $response->headers->set('Location', 'https://example.com/');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock('Redirection'), true);
        $listener->onKernelResponse($event);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('Redirection', $response->getContent());
    }

    public function testNonHtmlRedirectionIsNotIntercepted()
    {
        $response = new Response('Some content', 301);
        $response->headers->set('Location', 'https://example.com/');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request([], [], ['_format' => 'json']), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock('Redirection'), true);
        $listener->onKernelResponse($event);

        $this->assertEquals(301, $response->getStatusCode());
        $this->assertEquals('Some content', $response->getContent());
    }

    #[DataProvider('provideRedirectsWithFlashes')]
    public function testFlashesAreKeptForOneMoreRequestOnlyWhenTheRedirectIsIntercepted(bool $interceptRedirects, bool $isXmlHttpRequest, string $format, array $expectedFlashes)
    {
        $storage = new MockArraySessionStorage();
        $storage->setSessionData(['_symfony_flashes' => ['new' => ['info' => ['added by the previous request']]]]);
        $session = new Session($storage, null, new AutoExpireFlashBag());
        $session->getFlashBag()->add('success', 'added by the redirecting request');

        $request = new Request([], [], ['_format' => $format]);
        $request->setSession($session);
        if ($isXmlHttpRequest) {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        }

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SessionListener(new Container()));
        $dispatcher->addSubscriber(new ProfilerListener(new Profiler($this->createStub(ProfilerStorageInterface::class)), $requestStack));
        $dispatcher->addSubscriber(new WebDebugToolbarListener($this->getTwigMock('Redirection'), $interceptRedirects));

        $response = new RedirectResponse('https://example.com/');
        $dispatcher->dispatch(new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response), KernelEvents::RESPONSE);

        $this->assertFalse($session->isStarted());
        $this->assertSame($expectedFlashes, $session->getFlashBag()->peekAll());
    }

    public static function provideRedirectsWithFlashes(): iterable
    {
        yield 'intercepted' => [true, false, 'html', ['success' => ['added by the redirecting request'], 'info' => ['added by the previous request']]];
        yield 'not intercepted' => [false, false, 'html', ['success' => ['added by the redirecting request']]];
        yield 'XMLHttpRequest' => [true, true, 'html', ['success' => ['added by the redirecting request']]];
        yield 'non-HTML request' => [true, false, 'json', ['success' => ['added by the redirecting request']]];
    }

    public function testToolbarIsInjected()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals("<html><head></head><body>\nWDT\n</body></html>", $response->getContent());
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnNonHtmlContentType()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $response->headers->set('Content-Type', 'text/xml');
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnBinaryFileResponse()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_toolbar');
        file_put_contents($file, '<html><head></head><body></body></html>');

        try {
            $response = new BinaryFileResponse($file, 200, ['Content-Type' => 'text/html']);
            $response->headers->set('X-Debug-Token', 'xxxxxxxx');
            $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

            $listener = new WebDebugToolbarListener($this->getTwigMock());
            $listener->onKernelResponse($event);

            $this->assertFalse($response->getContent());
        } finally {
            @unlink($file);
        }
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnContentDispositionAttachment()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $response->headers->set('Content-Disposition', 'attachment; filename=test.html');
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    #[DataProvider('provideRedirects')]
    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnRedirection(int $statusCode)
    {
        $response = new Response('<html><head></head><body></body></html>', $statusCode);
        $response->headers->set('Location', 'https://example.com/');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    public static function provideRedirects(): array
    {
        return [
            [301],
            [302],
        ];
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedWhenThereIsNoNoXDebugTokenResponseHeader()
    {
        $response = new Response('<html><head></head><body></body></html>');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedWhenOnSubRequest()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnIncompleteHtmlResponses()
    {
        $response = new Response('<div>Some content</div>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<div>Some content</div>', $response->getContent());
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnXmlHttpRequests()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $request = new Request();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    #[Depends('testToolbarIsInjected')]
    public function testToolbarIsNotInjectedOnNonHtmlRequests()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request([], [], ['_format' => 'json']), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());
        $listener->onKernelResponse($event);

        $this->assertEquals('<html><head></head><body></body></html>', $response->getContent());
    }

    public function testXDebugUrlHeader()
    {
        $response = new Response();
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator
            ->expects($this->once())
            ->method('generate')
            ->with('_profiler', ['token' => 'xxxxxxxx'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('http://mydomain.com/_profiler/xxxxxxxx')
        ;

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, $urlGenerator);
        $listener->onKernelResponse($event);

        $this->assertEquals('http://mydomain.com/_profiler/xxxxxxxx', $response->headers->get('X-Debug-Token-Link'));
    }

    public function testThrowingUrlGenerator()
    {
        $response = new Response();
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator
            ->expects($this->once())
            ->method('generate')
            ->with('_profiler', ['token' => 'xxxxxxxx'])
            ->willThrowException(new \Exception('foo'))
        ;

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, $urlGenerator);
        $listener->onKernelResponse($event);

        $this->assertEquals('Exception: foo', $response->headers->get('X-Debug-Error'));
    }

    public function testThrowingErrorCleanup()
    {
        $response = new Response();
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator
            ->expects($this->once())
            ->method('generate')
            ->with('_profiler', ['token' => 'xxxxxxxx'])
            ->willThrowException(new \Exception("This\nmultiline\r\ntabbed text should\tcome out\r on\n \ta single plain\r\nline"))
        ;

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, $urlGenerator);
        $listener->onKernelResponse($event);

        $this->assertEquals('Exception: This multiline tabbed text should come out on a single plain line', $response->headers->get('X-Debug-Error'));
    }

    public function testCspNonceIsForwardedToDumpDataCollectorWhenDumperWasUsed()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $cspHandler = $this->createMock(ContentSecurityPolicyHandler::class);
        $cspHandler->expects($this->never())
            ->method('disableCsp');
        $cspHandler->expects($this->once())
            ->method('updateResponseHeaders')
            ->willReturn(['csp_script_nonce' => 'script-abc', 'csp_style_nonce' => 'style-xyz']);

        $dumpDataCollector = $this->createMock(DumpDataCollector::class);
        $dumpDataCollector->expects($this->once())
            ->method('getDumpsCount')
            ->willReturn(1);
        $dumpDataCollector->expects($this->once())
            ->method('setNonce')
            ->with('script-abc', 'style-xyz');

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', $cspHandler, $dumpDataCollector);
        $listener->onKernelResponse($event);

        $this->assertEquals("<html><head></head><body>\nWDT\n</body></html>", $response->getContent());
    }

    public function testCspNonceIsNotForwardedIfDumperWasNotUsed()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $cspHandler = $this->createMock(ContentSecurityPolicyHandler::class);
        $cspHandler->expects($this->never())
            ->method('disableCsp');
        $dumpDataCollector = $this->createMock(DumpDataCollector::class);
        $dumpDataCollector->expects($this->once())
            ->method('getDumpsCount')
            ->willReturn(0);
        $dumpDataCollector->expects($this->never())
            ->method('setNonce');

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', $cspHandler, $dumpDataCollector);
        $listener->onKernelResponse($event);

        $this->assertEquals("<html><head></head><body>\nWDT\n</body></html>", $response->getContent());
    }

    public function testDumpsWrittenWhileProfilingGetTheCspNoncesOfTheResponse()
    {
        $request = new Request();
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $dumpDataCollector = new DumpDataCollector(null, null, null, $requestStack);
        $dumpDataCollector->dump((new VarCloner())->cloneVar('foo'));
        $profiler = new Profiler($this->createStub(ProfilerStorageInterface::class));
        $profiler->add($dumpDataCollector);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ProfilerListener($profiler, $requestStack));
        $dispatcher->addSubscriber(new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', new ContentSecurityPolicyHandler(new NonceGenerator()), $dumpDataCollector));

        $response = new Response('<h1>No body tag, so the dumps are written to the output</h1>', 200, ['Content-Type' => 'text/html', 'Content-Security-Policy' => "default-src 'self'"]);
        ob_start();
        $dispatcher->dispatch(new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response), KernelEvents::RESPONSE);
        // the profile is never saved here, so the collector would write the dumps again when destructed
        $dumpDataCollector->reset();
        $output = ob_get_clean();

        $this->assertSame(1, preg_match('/<script nonce="([^"]+)">/', $output, $scriptNonce));
        $this->assertSame(1, preg_match('/<style nonce="([^"]+)">/', $output, $styleNonce));
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' 'nonce-".$scriptNonce[1]."'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline' 'nonce-".$styleNonce[1]."'", $response->headers->get('Content-Security-Policy'));
        $this->assertFalse($response->headers->has('X-SymfonyProfiler-Script-Nonce'));
    }

    public function testNullContentTypeWithNoDebugEnv()
    {
        $response = new Response('<html><head></head><body></body></html>');
        $response->headers->set('Content-Type', null);
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null);
        $listener->onKernelResponse($event);

        $this->expectNotToPerformAssertions();
    }

    public function testAjaxReplaceHeaderOnDisabledToolbar()
    {
        $response = new Response();
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::DISABLED, null, '', null, null, true);
        $listener->onKernelResponse($event);

        $this->assertFalse($response->headers->has('Symfony-Debug-Toolbar-Replace'));
    }

    public function testAjaxReplaceHeaderOnDisabledReplace()
    {
        $response = new Response();
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', null, null);
        $listener->onKernelResponse($event);

        $this->assertFalse($response->headers->has('Symfony-Debug-Toolbar-Replace'));
    }

    public function testAjaxReplaceHeaderOnEnabledAndNonXHR()
    {
        $response = new Response();
        $event = new ResponseEvent($this->createStub(KernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', null, null, true);
        $listener->onKernelResponse($event);

        $this->assertFalse($response->headers->has('Symfony-Debug-Toolbar-Replace'));
    }

    public function testAjaxReplaceHeaderOnEnabledAndXHR()
    {
        $request = new Request();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $response = new Response();
        $event = new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', null, null, true);
        $listener->onKernelResponse($event);

        $this->assertSame('1', $response->headers->get('Symfony-Debug-Toolbar-Replace'));
    }

    public function testAjaxReplaceHeaderOnEnabledAndXHRButPreviouslySet()
    {
        $request = new Request();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $response = new Response();
        $response->headers->set('Symfony-Debug-Toolbar-Replace', '0');
        $event = new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock(), false, WebDebugToolbarListener::ENABLED, null, '', null, null, true);
        $listener->onKernelResponse($event);

        $this->assertSame('0', $response->headers->get('Symfony-Debug-Toolbar-Replace'));
    }

    public function testEventStreamResponseHasDebugEvents()
    {
        if (!class_exists(EventStreamResponse::class)) {
            self::markTestSkipped('This test requires symfony/http-foundation >= 7.3');
        }

        $request = new Request();
        $response = new EventStreamResponse(
            static fn () => yield new ServerEvent('some data'),
            200,
            [
                'X-Debug-Token' => 'aabbcc',
                'X-Debug-Token-Link' => 'test://foobar',
            ],
        );
        $event = new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());

        $listener->onKernelResponse($event);

        $this->expectOutputString(
            <<<'EVENTSTREAM'
                event: symfony:debug:started
                data: aabbcc
                data: test://foobar

                data: some data

                event: symfony:debug:finished
                data: -


                EVENTSTREAM
        );
        $response->send(false);
    }

    public function testEventStreamResponseHasDebugEventForException()
    {
        if (!class_exists(EventStreamResponse::class)) {
            self::markTestSkipped('This test requires symfony/http-foundation >= 7.3');
        }

        $request = new Request();
        $response = new EventStreamResponse(
            static function () {
                yield new ServerEvent('some data');
                throw new \RuntimeException('Something went wrong');
            },
            200,
            [
                'X-Debug-Token' => 'aabbcc',
                'X-Debug-Token-Link' => 'test://foobar',
            ],
        );
        $event = new ResponseEvent($this->createStub(KernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigMock());

        $listener->onKernelResponse($event);

        $this->expectOutputString(
            <<<'EVENTSTREAM'
                event: symfony:debug:started
                data: aabbcc
                data: test://foobar

                data: some data

                event: symfony:debug:error
                data: error

                event: symfony:debug:finished
                data: -


                EVENTSTREAM
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Something went wrong');
        $response->send(false);
    }

    protected function getTwigMock(string $render = 'WDT')
    {
        $templating = $this->createStub(Environment::class);
        $templating
            ->method('render')
            ->willReturn($render);

        return $templating;
    }
}
