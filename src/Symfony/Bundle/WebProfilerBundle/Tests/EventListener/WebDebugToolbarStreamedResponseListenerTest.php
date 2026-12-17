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
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\EventListener\WebDebugToolbarListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

class WebDebugToolbarStreamedResponseListenerTest extends TestCase
{
    #[DataProvider('provideInjectedToolbarHtml')]
    public function testInjectToolbar(string $content, string $expected)
    {
        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $m = new \ReflectionMethod($listener, 'injectToolbar');

        $response = new StreamedResponse($this->createCallbackFromContent($content));

        $m->invoke($listener, $response, Request::create('/'), ['csp_script_nonce' => 'scripto', 'csp_style_nonce' => 'stylo']);
        $this->assertSame($expected, $this->getContentFromStreamedResponse($response));
    }

    public static function provideInjectedToolbarHtml(): array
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

    public function testAjaxInterceptorIsNotInjectedInStreamedResponses()
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturnCallback(static fn (string $template): string => '@WebProfiler/Profiler/ajax_interceptor.html.twig' === $template ? 'AJAX' : 'WDT');
        $listener = new WebDebugToolbarListener($twig);
        $m = new \ReflectionMethod($listener, 'injectToolbar');

        $response = new StreamedResponse(static function () {
            echo '<html><body><script>var config = ';
            echo '{"debug": true}';
            echo ";\nvar tpl = '<script>x()</' + 'script>';\n</script></body></html>";
        });

        $m->invoke($listener, $response, Request::create('/'), []);
        $this->assertSame("<html><body><script>var config = {\"debug\": true};\nvar tpl = '<script>x()</' + 'script>';\n</script>\nWDT\n</body></html>", $this->getContentFromStreamedResponse($response));
    }

    #[DataProvider('provideRedirects')]
    public function testHtmlRedirectionIsIntercepted(int $statusCode)
    {
        $response = new StreamedResponse($this->createCallbackFromContent('Some content'), $statusCode);
        $response->headers->set('Location', 'https://example.com/');
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $event = new ResponseEvent($this->createStub(Kernel::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub('Redirection'), true);
        $listener->onKernelResponse($event);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Redirection', $this->getContentFromStreamedResponse($response));
    }

    public static function provideRedirects(): array
    {
        return [
            [301],
            [302],
            [307],
            [308],
        ];
    }

    public function testToolbarIsInjected()
    {
        $response = new StreamedResponse($this->createCallbackFromContent('<html><head></head><body></body></html>'));
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(Kernel::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $listener->onKernelResponse($event);

        $this->assertSame("<html><head></head><body>\nWDT\n</body></html>", $this->getContentFromStreamedResponse($response));
    }

    public function testToolbarIsNotInjectedOnIncompleteHtmlResponses()
    {
        $response = new StreamedResponse($this->createCallbackFromContent('<div>Some content</div>'));
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(Kernel::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $listener->onKernelResponse($event);

        $this->assertSame('<div>Some content</div>', $this->getContentFromStreamedResponse($response));
    }

    public function testToolbarIsNotInjectedOnXmlHttpRequests()
    {
        $response = new StreamedResponse($this->createCallbackFromContent('<html><head></head><body></body></html>'));
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $request = new Request();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $event = new ResponseEvent($this->createStub(Kernel::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $listener->onKernelResponse($event);

        $this->assertSame('<html><head></head><body></body></html>', $this->getContentFromStreamedResponse($response));
    }

    public function testToolbarIsNotInjectedOnSubRequest()
    {
        $response = new StreamedResponse($this->createCallbackFromContent('<html><head></head><body></body></html>'));
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');

        $event = new ResponseEvent($this->createStub(Kernel::class), new Request(), HttpKernelInterface::SUB_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $listener->onKernelResponse($event);

        $this->assertSame('<html><head></head><body></body></html>', $this->getContentFromStreamedResponse($response));
    }

    public function testToolbarIsNotInjectedOnContentDispositionAttachment()
    {
        $response = new StreamedResponse($this->createCallbackFromContent('<html><head></head><body></body></html>'));
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $response->headers->set('Content-Disposition', 'attachment; filename=test.html');

        $event = new ResponseEvent($this->createStub(Kernel::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $listener->onKernelResponse($event);

        $this->assertSame('<html><head></head><body></body></html>', $this->getContentFromStreamedResponse($response));
    }

    public function testToolbarIsNotInjectedOnNonHtmlContentType()
    {
        $response = new StreamedResponse($this->createCallbackFromContent('<html><head></head><body></body></html>'));
        $response->headers->set('X-Debug-Token', 'xxxxxxxx');
        $response->headers->set('Content-Type', 'text/xml');

        $event = new ResponseEvent($this->createStub(Kernel::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response);

        $listener = new WebDebugToolbarListener($this->getTwigStub());
        $listener->onKernelResponse($event);

        $this->assertSame('<html><head></head><body></body></html>', $this->getContentFromStreamedResponse($response));
    }

    public function testListenerPriorityIsLowerThanProfilerListener()
    {
        $events = WebDebugToolbarListener::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::RESPONSE, $events);
        $this->assertSame([['method' => 'keepFlashesOfInterceptedRedirects', 'priority' => -999, 'before' => SessionListener::class], ['method' => 'applyCspNoncesToDumps', 'priority' => -1023, 'before' => ProfilerListener::class], ['method' => 'onKernelResponse', 'priority' => -2048, 'after' => ProfilerListener::class]], $events[KernelEvents::RESPONSE]);
    }

    private function getTwigStub(string $render = 'WDT'): Environment
    {
        $templating = $this->createStub(Environment::class);
        $templating->method('render')
            ->willReturn($render);

        return $templating;
    }

    private function createCallbackFromContent(string $content): callable
    {
        return static function () use ($content): void {
            echo $content;
        };
    }

    private function getContentFromStreamedResponse(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();
        $content = ob_get_contents();
        ob_end_clean();

        return $content;
    }
}
