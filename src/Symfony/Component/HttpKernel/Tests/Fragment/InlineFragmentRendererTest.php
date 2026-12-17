<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\Fragment;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Fragment\InlineFragmentRenderer;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('time-sensitive')]
class InlineFragmentRendererTest extends TestCase
{
    public function testRender()
    {
        $strategy = new InlineFragmentRenderer($this->getKernel(new Response('foo')));

        $this->assertEquals('foo', $strategy->render('/', Request::create('/'))->getContent());
    }

    public function testRenderWithControllerReference()
    {
        $strategy = new InlineFragmentRenderer($this->getKernel(new Response('foo')));

        $this->assertEquals('foo', $strategy->render(new ControllerReference('main_controller', [], []), Request::create('/'))->getContent());
    }

    public function testRenderWithObjectsAsAttributes()
    {
        $object = new \stdClass();

        $subRequest = Request::create('/_fragment?_path=_format%3Dhtml%26_locale%3Den%26_controller%3Dmain_controller');
        $subRequest->attributes->replace(['object' => $object, '_format' => 'html', '_controller' => 'main_controller', '_locale' => 'en']);
        $subRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
        $subRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $subRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        $subRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($subRequest));

        $this->assertSame('foo', $strategy->render(new ControllerReference('main_controller', ['object' => $object], []), Request::create('/'))->getContent());
    }

    public function testRenderWithTrustedHeaderDisabled()
    {
        Request::setTrustedProxies([], 0);

        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
        $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest, Request::HEADER_X_FORWARDED_FOR));
        $this->assertSame('foo', $strategy->render('/', Request::create('/'))->getContent());

        Request::setTrustedProxies([], -1);
    }

    public function testRenderExceptionNoIgnoreErrors()
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->never())->method('dispatch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        $strategy = new InlineFragmentRenderer($this->getKernel(new \RuntimeException('foo')), $dispatcher, $logger);

        $this->expectException(\RuntimeException::class);
        $strategy->render('/', Request::create('/'));
    }

    public function testRenderExceptionIgnoreErrors()
    {
        $exception = new \RuntimeException('foo');
        $kernel = $this->getKernel($exception);
        $request = Request::create('/');
        $expectedEvent = new ExceptionEvent($kernel, $request, $kernel::SUB_REQUEST, $exception);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->with($expectedEvent, KernelEvents::EXCEPTION);

        $strategy = new InlineFragmentRenderer($kernel, $dispatcher);

        $this->assertSame('', $strategy->render('/', $request, ['ignore_errors' => true])->getContent());
    }

    public function testRenderExceptionIgnoreErrorsWithAlt()
    {
        $strategy = new InlineFragmentRenderer($this->getKernel(static function (): Response {
            static $firstCall = true;

            if ($firstCall) {
                $firstCall = false;

                throw new \RuntimeException('foo');
            }

            return new Response('bar');
        }));

        $this->assertEquals('bar', $strategy->render('/', Request::create('/'), ['ignore_errors' => true, 'alt' => '/foo'])->getContent());
    }

    public function testRenderExceptionWithAltIsLogged()
    {
        $exception = new \RuntimeException('foo');
        $kernel = $this->getKernel(static fn (Request $subRequest) => '/foo' === $subRequest->getPathInfo() ? new Response('bar') : throw $exception);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->never())->method('dispatch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(\sprintf('Exception thrown when rendering the "/" fragment, using its "alt" URI instead (RuntimeException: foo at %s line %d)', basename(__FILE__), $exception->getLine()), ['exception' => $exception]);

        $strategy = new InlineFragmentRenderer($kernel, $dispatcher, $logger);

        $this->assertSame('bar', $strategy->render('/', Request::create('/'), ['alt' => '/foo'])->getContent());
    }

    public function testRenderExceptionWithAltIsLoggedWithoutPlaceholderForTheException()
    {
        $exception = new \RuntimeException('Invalid "{exception}".');
        $kernel = $this->getKernel(static fn (Request $subRequest) => '/foo' === $subRequest->getPathInfo() ? new Response('bar') : throw $exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(\sprintf('Exception thrown when rendering the "/" fragment, using its "alt" URI instead (RuntimeException: Invalid "{ exception }". at %s line %d)', basename(__FILE__), $exception->getLine()), ['exception' => $exception]);

        $strategy = new InlineFragmentRenderer($kernel, null, $logger);

        $this->assertSame('bar', $strategy->render('/', Request::create('/'), ['alt' => '/foo'])->getContent());
    }

    public function testRenderControllerReferenceExceptionWithAltIsLogged()
    {
        $exception = new \RuntimeException('foo');
        $kernel = $this->getKernel(static fn (Request $subRequest) => '/foo' === $subRequest->getPathInfo() ? new Response('bar') : throw $exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(\sprintf('Exception thrown when rendering the "main_controller" fragment, using its "alt" URI instead (RuntimeException: foo at %s line %d)', basename(__FILE__), $exception->getLine()), ['exception' => $exception]);

        $strategy = new InlineFragmentRenderer($kernel, null, $logger);

        $this->assertSame('bar', $strategy->render(new ControllerReference('main_controller'), Request::create('/'), ['alt' => '/foo'])->getContent());
    }

    public function testRenderExceptionIgnoreErrorsWithAltIsDispatchedButNotLogged()
    {
        $exception = new \RuntimeException('foo');
        $kernel = $this->getKernel(static fn (Request $subRequest) => '/foo' === $subRequest->getPathInfo() ? new Response('bar') : throw $exception);
        $request = Request::create('/');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->with(new ExceptionEvent($kernel, $request, $kernel::SUB_REQUEST, $exception), KernelEvents::EXCEPTION);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        $strategy = new InlineFragmentRenderer($kernel, $dispatcher, $logger);

        $this->assertSame('bar', $strategy->render('/', $request, ['ignore_errors' => true, 'alt' => '/foo'])->getContent());
    }

    private function getKernel($returnValue)
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $mocker = $kernel
            ->method('handle')
        ;

        if ($returnValue instanceof \Exception) {
            $mocker->willThrowException($returnValue);
        } elseif ($returnValue instanceof \Closure) {
            $mocker->willReturnCallback($returnValue);
        } else {
            $mocker->willReturn(...(\is_array($returnValue) ? $returnValue : [$returnValue]));
        }

        return $kernel;
    }

    public function testExceptionInSubRequestsDoesNotMangleOutputBuffers()
    {
        $controllerResolver = $this->createMock(ControllerResolverInterface::class);
        $controllerResolver
            ->expects($this->once())
            ->method('getController')
            ->willReturn(static function () {
                ob_start();
                echo 'bar';
                throw new \RuntimeException();
            })
        ;

        $argumentResolver = $this->createMock(ArgumentResolverInterface::class);
        $argumentResolver
            ->expects($this->once())
            ->method('getArguments')
            ->willReturn([])
        ;

        $kernel = new HttpKernel(new EventDispatcher(), $controllerResolver, new RequestStack(), $argumentResolver);
        $renderer = new InlineFragmentRenderer($kernel);

        // simulate a main request with output buffering
        ob_start();
        echo 'Foo';

        // simulate a sub-request with output buffering and an exception
        $renderer->render('/', Request::create('/'), ['ignore_errors' => true]);

        $this->assertEquals('Foo', ob_get_clean());
    }

    public function testLocaleAndFormatAreKeptInSubrequest()
    {
        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->attributes->set('_format', 'foo');
        $expectedSubRequest->setLocale('fr');
        if (Request::HEADER_X_FORWARDED_FOR & Request::getTrustedHeaderSet()) {
            $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
            $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        }
        $expectedSubRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $expectedSubRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest, Request::getTrustedHeaderSet()));

        $request = Request::create('/');
        $request->attributes->set('_format', 'foo');
        $request->setLocale('fr');
        $strategy->render('/', $request);
    }

    public function testESIHeaderIsKeptInSubrequest()
    {
        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $expectedSubRequest->server->set('HTTP_SURROGATE_CAPABILITY', 'abc="ESI/1.0"');

        if (Request::HEADER_X_FORWARDED_FOR & Request::getTrustedHeaderSet()) {
            $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
            $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        }
        $expectedSubRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $expectedSubRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest, Request::getTrustedHeaderSet()));

        $request = Request::create('/');
        $request->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $strategy->render('/', $request);
    }

    public function testESIHeaderIsKeptInSubrequestWithTrustedHeaderDisabled()
    {
        Request::setTrustedProxies([], Request::HEADER_FORWARDED);

        $this->testESIHeaderIsKeptInSubrequest();

        Request::setTrustedProxies([], -1);
    }

    public function testHeadersSetOnTheRequestAreKeptInSubrequest()
    {
        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->headers->set('X-Custom', 'foo');
        $expectedSubRequest->server->set('HTTP_X_CUSTOM', 'foo');

        if (Request::HEADER_X_FORWARDED_FOR & Request::getTrustedHeaderSet()) {
            $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
            $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        }
        $expectedSubRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $expectedSubRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest));

        $request = Request::create('/');
        $request->headers->set('X-Custom', 'foo');
        $strategy->render('/', $request);
    }

    public function testForwardedProtoSetOnTheRequestIsSeenBySubrequest()
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        try {
            $kernel = $this->createMock(HttpKernelInterface::class);
            $kernel
                ->expects($this->once())
                ->method('handle')
                ->with($this->callback(static fn (Request $subRequest) => 'https' === $subRequest->getScheme()))
                ->willReturn(new Response('foo'))
            ;

            $request = Request::create('/');
            $request->headers->set('X-Forwarded-Proto', 'https');

            (new InlineFragmentRenderer($kernel))->render('/', $request);
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public function testHeadersPossiblyResultingIn304AreNotAssignedToSubrequest()
    {
        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
        $expectedSubRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        $expectedSubRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest));
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_IF_MODIFIED_SINCE' => 'Fri, 01 Jan 2016 00:00:00 GMT', 'HTTP_IF_NONE_MATCH' => '*']);
        $strategy->render('/', $request);
    }

    public function testSubRequestDoesNotReadTheBodyOfTheMainRequest()
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->once())
            ->method('handle')
            ->willReturnCallback(static function (Request $request) use (&$subRequest): Response {
                $subRequest = $request;

                return new Response('foo');
            });

        $strategy = new InlineFragmentRenderer($kernel);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"foo":"bar"}');

        $this->assertSame('foo', $strategy->render('/', $request)->getContent());

        // a null content would be read from php://input, which holds the body of the main request
        $content = new \ReflectionProperty(Request::class, 'content');
        $this->assertSame('', $content->getValue($subRequest));
    }

    public function testRoutingContextOfTheParentIgnoresUntrustedHeadersAfterSubRequest()
    {
        $context = new RequestContext();
        $matcher = $this->createStub(UrlMatcherInterface::class);
        $matcher->method('getContext')->willReturn($context);
        $matcher->method('match')->willReturn(['_controller' => static fn () => new Response('fragment')]);

        $requestStack = new RequestStack();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener($matcher, $requestStack, $context));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());
        $renderer = new InlineFragmentRenderer($kernel);

        $request = Request::create('http://example.com/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_HOST' => 'evil.example', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        $request->attributes->set('_controller', static function () use ($renderer, $request, $context): Response {
            $renderer->render('/fragment', $request);

            return new Response($context->getScheme().'://'.$context->getHost());
        });

        $this->assertSame('http://example.com', $kernel->handle($request)->getContent());
    }

    public function testRoutingContextOfTheParentIgnoresUntrustedHeadersAfterSubRequestAnsweredBeforeRouting()
    {
        $context = new RequestContext();
        $matcher = $this->createStub(UrlMatcherInterface::class);
        $matcher->method('getContext')->willReturn($context);

        $requestStack = new RequestStack();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RouterListener($matcher, $requestStack, $context));
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) {
            if (!$event->isMainRequest()) {
                $event->setResponse(new Response('fragment'));
            }
        }, 64);
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), $requestStack, new ArgumentResolver());
        $renderer = new InlineFragmentRenderer($kernel);

        $request = Request::create('http://example.com/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_HOST' => 'evil.example', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        $request->attributes->set('_controller', static function () use ($renderer, $request, $context): Response {
            $renderer->render('/fragment', $request);

            return new Response($context->getScheme().'://'.$context->getHost());
        });

        $this->assertSame('http://example.com', $kernel->handle($request)->getContent());
    }

    public function testFirstTrustedProxyIsSetAsRemote()
    {
        Request::setTrustedProxies(['1.1.1.1'], -1);

        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $expectedSubRequest->server->set('HTTP_SURROGATE_CAPABILITY', 'abc="ESI/1.0"');
        $expectedSubRequest->server->set('REMOTE_ADDR', '127.0.0.1');
        $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
        $expectedSubRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        $expectedSubRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest));

        $request = Request::create('/');
        $request->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $strategy->render('/', $request);

        Request::setTrustedProxies([], -1);
    }

    public function testIpAddressOfRangedTrustedProxyIsSetAsRemote()
    {
        $expectedSubRequest = Request::create('/');
        $expectedSubRequest->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $expectedSubRequest->server->set('HTTP_SURROGATE_CAPABILITY', 'abc="ESI/1.0"');
        $expectedSubRequest->server->set('REMOTE_ADDR', '127.0.0.1');
        $expectedSubRequest->headers->set('x-forwarded-for', ['127.0.0.1']);
        $expectedSubRequest->headers->set('forwarded', ['for="127.0.0.1";host="localhost";proto=http']);
        $expectedSubRequest->server->set('HTTP_X_FORWARDED_FOR', '127.0.0.1');
        $expectedSubRequest->server->set('HTTP_FORWARDED', 'for="127.0.0.1";host="localhost";proto=http');

        Request::setTrustedProxies(['1.1.1.1/24'], -1);

        $strategy = new InlineFragmentRenderer($this->getKernelExpectingRequest($expectedSubRequest));

        $request = Request::create('/');
        $request->headers->set('Surrogate-Capability', 'abc="ESI/1.0"');
        $strategy->render('/', $request);

        Request::setTrustedProxies([], -1);
    }

    public function testStatelessAttributeIsForwardedByDefault()
    {
        $request = Request::create('/');
        $request->attributes->set('_stateless', true);

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel
            ->expects($this->once())
            ->method('handle')
            ->with($this->callback(static fn (Request $subRequest) => $subRequest->attributes->get('_stateless')))
        ;
        $strategy = new InlineFragmentRenderer($kernel);
        $strategy->render('/', $request);
    }

    public function testStatelessAttributeCanBeDisabled()
    {
        $request = Request::create('/');
        $request->attributes->set('_stateless', true);

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel
            ->expects($this->once())
            ->method('handle')
            ->with($this->callback(static fn (Request $subRequest) => !$subRequest->attributes->get('_stateless')))
        ;
        $strategy = new InlineFragmentRenderer($kernel);
        $strategy->render(new ControllerReference('main_controller', ['_stateless' => false]), $request);
    }

    /**
     * Creates a Kernel expecting a request equals to $request.
     */
    private function getKernelExpectingRequest(Request $expectedRequest, int $trustedHeaderSet = -1)
    {
        $expectedRequest->server->set(Request::SUB_REQUEST_TRUSTED_HEADER_SET, $trustedHeaderSet);

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel
            ->expects($this->once())
            ->method('handle')
            ->with($this->callback(static function (Request $request) use ($expectedRequest): bool {
                $expectedRequest->server->remove('REQUEST_TIME_FLOAT');
                $request->server->remove('REQUEST_TIME_FLOAT');
                $expectedRequest->server->remove('REQUEST_TIME');
                $request->server->remove('REQUEST_TIME');

                return $expectedRequest == $request;
            }))
            ->willReturn(new Response('foo'));

        return $kernel;
    }
}

class Bar
{
    public string $bar = 'bar';

    public function getBar()
    {
        return $this->bar;
    }
}
