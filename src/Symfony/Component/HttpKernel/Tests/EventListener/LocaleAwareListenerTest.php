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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\LocaleAwareListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;

class LocaleAwareListenerTest extends TestCase
{
    private LocaleAwareListener $listener;
    private MockObject&LocaleAwareInterface $localeAwareService;
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->localeAwareService = $this->createMock(LocaleAwareInterface::class);
        $this->requestStack = new RequestStack();
        $this->listener = new LocaleAwareListener(new \ArrayIterator([$this->localeAwareService]), $this->requestStack);
    }

    public function testLocaleIsSetInOnKernelRequest()
    {
        $this->localeAwareService
            ->expects($this->once())
            ->method('setLocale')
            ->with($this->equalTo('fr'));

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $this->createRequest('fr'), HttpKernelInterface::MAIN_REQUEST);
        $this->listener->onKernelRequest($event);
    }

    public function testDefaultLocaleIsUsedOnExceptionsInOnKernelRequest()
    {
        $this->localeAwareService
            ->expects($this->exactly(2))
            ->method('setLocale')
            ->willReturnCallback(function (string $locale): void {
                static $counter = 0;

                if (1 === ++$counter) {
                    throw new \InvalidArgumentException();
                }

                $this->assertSame('en', $locale);
            })
        ;

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $this->createRequest('fr'), HttpKernelInterface::MAIN_REQUEST);
        $this->listener->onKernelRequest($event);
    }

    public function testLocaleIsSetInOnKernelFinishRequestWhenParentRequestExists()
    {
        $this->localeAwareService
            ->expects($this->once())
            ->method('setLocale')
            ->with($this->equalTo('fr'));

        $this->requestStack->push($this->createRequest('fr'));
        $this->requestStack->push($subRequest = $this->createRequest('de'));

        $event = new FinishRequestEvent($this->createStub(HttpKernelInterface::class), $subRequest, HttpKernelInterface::SUB_REQUEST);
        $this->listener->onKernelFinishRequest($event);
    }

    public function testLocaleIsSetToDefaultOnKernelFinishRequestWhenParentRequestDoesNotExist()
    {
        $this->localeAwareService
            ->expects($this->once())
            ->method('setLocale')
            ->with($this->equalTo('en'));

        $this->requestStack->push($subRequest = $this->createRequest('de'));

        $event = new FinishRequestEvent($this->createStub(HttpKernelInterface::class), $subRequest, HttpKernelInterface::SUB_REQUEST);
        $this->listener->onKernelFinishRequest($event);
    }

    public function testDefaultLocaleIsUsedOnExceptionsInOnKernelFinishRequest()
    {
        $this->localeAwareService
            ->expects($this->exactly(2))
            ->method('setLocale')
            ->willReturnCallback(function (string $locale): void {
                static $counter = 0;

                if (1 === ++$counter) {
                    throw new \InvalidArgumentException();
                }

                $this->assertSame('en', $locale);
            })
        ;

        $this->requestStack->push($this->createRequest('fr'));
        $this->requestStack->push($subRequest = $this->createRequest('de'));

        $event = new FinishRequestEvent($this->createStub(HttpKernelInterface::class), $subRequest, HttpKernelInterface::SUB_REQUEST);
        $this->listener->onKernelFinishRequest($event);
    }

    public function testLocaleAwareServicesAreIteratedOnce()
    {
        $this->localeAwareService->expects($this->exactly(2))->method('setLocale');

        $services = new class([$this->localeAwareService]) implements \IteratorAggregate {
            public int $iterations = 0;

            public function __construct(private array $services)
            {
            }

            public function getIterator(): \Iterator
            {
                ++$this->iterations;

                return new \ArrayIterator($this->services);
            }
        };
        $listener = new LocaleAwareListener($services, $this->requestStack);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->requestStack->push($request = $this->createRequest('fr'));
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->requestStack->pop();

        $this->assertSame(1, $services->iterations);
    }

    public function testLocaleSetOutsideOfTheListenerIsRestoredAfterASubRequest()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = new class implements LocaleAwareInterface {
            private string $locale = 'en';

            public function setLocale(string $locale): void
            {
                $this->locale = $locale;
            }

            public function getLocale(): string
            {
                return $this->locale;
            }
        };
        $listener = new LocaleAwareListener(new \ArrayIterator([$service]), $this->requestStack);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->requestStack->push($mainRequest = $this->createRequest('en'));
        $listener->onKernelRequest(new RequestEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST));

        $service->setLocale('fr');

        $this->requestStack->push($subRequest = $this->createRequest('de'));
        $listener->onKernelRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
        $this->assertSame('de', $service->getLocale());

        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
        $this->requestStack->pop();

        $this->assertSame('fr', $service->getLocale());
    }

    public function testSubRequestDoesNotFailOnAServiceWithAnUninitializedLocale()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = new class implements LocaleAwareInterface {
            private string $locale;

            public function setLocale(string $locale): void
            {
                $this->locale = $locale;
            }

            public function getLocale(): string
            {
                return $this->locale;
            }
        };
        $listener = new LocaleAwareListener(new \ArrayIterator([$service]), $this->requestStack);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->requestStack->push($mainRequest = $this->createRequest('fr'));
        $this->requestStack->push($subRequest = $this->createRequest('de'));
        $listener->onKernelRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));

        $this->assertSame('de', $service->getLocale());

        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
        $this->requestStack->pop();

        $this->assertSame('fr', $service->getLocale());
    }

    public function testSubRequestDoesNotHideAnUnrelatedErrorThrownByGetLocale()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = new class implements LocaleAwareInterface {
            private ?LocaleAwareInterface $inner = null;

            public function setLocale(string $locale): void
            {
            }

            public function getLocale(): string
            {
                return $this->inner->getLocale();
            }
        };
        $listener = new LocaleAwareListener(new \ArrayIterator([$service]), $this->requestStack);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->requestStack->push($mainRequest = $this->createRequest('fr'));
        $listener->onKernelRequest(new RequestEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST));

        $this->requestStack->push($subRequest = $this->createRequest('de'));

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Call to a member function getLocale() on null');

        $listener->onKernelRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
    }

    public function testLocaleIsPreservedInStreamedResponseCallback()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $kernel = $this->createHttpKernel($service, static function () use ($service, &$localeDuringCallback) {
            return new StreamedResponse(static function () use ($service, &$localeDuringCallback): void {
                $localeDuringCallback = $service->getLocale();
            });
        });

        $response = $kernel->handle($this->createRequest('fr'));

        $this->assertSame('en', $service->getLocale());

        $response->sendContent();

        $this->assertSame('fr', $localeDuringCallback);
        $this->assertSame('en', $service->getLocale());
    }

    public function testLocaleSetOutsideOfTheListenerIsPreservedInStreamedResponseCallback()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $kernel = $this->createHttpKernel($service, static function () use ($service, &$localeDuringCallback) {
            $service->setLocale('de');

            return new StreamedResponse(static function () use ($service, &$localeDuringCallback): void {
                $localeDuringCallback = $service->getLocale();
            });
        });

        $response = $kernel->handle($this->createRequest('fr'));

        $this->assertSame('en', $service->getLocale());

        $response->sendContent();

        $this->assertSame('de', $localeDuringCallback);
        $this->assertSame('en', $service->getLocale());
    }

    public function testLocaleIsRestoredWhenStreamedResponseCallbackThrows()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $kernel = $this->createHttpKernel($service, static function () use ($service, &$localeDuringCallback) {
            return new StreamedResponse(static function () use ($service, &$localeDuringCallback): void {
                $localeDuringCallback = $service->getLocale();

                throw new \RuntimeException('Streaming failed.');
            });
        });

        $response = $kernel->handle($this->createRequest('fr'));

        try {
            $response->sendContent();
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Streaming failed.', $e->getMessage());
        }

        $this->assertSame('fr', $localeDuringCallback);
        $this->assertSame('en', $service->getLocale());
    }

    public function testLocaleIsRestoredToParentRequestForSubRequestStreamedResponse()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $kernel = $this->createHttpKernel($service, static function (Request $request) use ($service, &$localeDuringCallback) {
            return new StreamedResponse(static function () use ($service, &$localeDuringCallback): void {
                $localeDuringCallback = $service->getLocale();
            });
        });

        $mainRequest = $this->createRequest('fr');
        $this->requestStack->push($mainRequest);
        $service->setLocale('fr');

        $subResponse = $kernel->handle($this->createRequest('de'), HttpKernelInterface::SUB_REQUEST);

        $this->assertSame('fr', $service->getLocale());

        $subResponse->sendContent();

        $this->assertSame('de', $localeDuringCallback);
        $this->assertSame('fr', $service->getLocale());

        $this->requestStack->pop();
    }

    public function testStreamedResponseCallbackMakingSubRequestKeepsLocale()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $locales = [];
        $kernel = null;
        $kernel = $this->createHttpKernel($service, function (Request $request) use ($service, &$locales, &$kernel) {
            if ('de' === $request->getLocale()) {
                $locales[] = $service->getLocale();

                return new Response();
            }

            return new StreamedResponse(function () use ($service, &$locales, &$kernel): void {
                $locales[] = $service->getLocale();
                $kernel->handle($this->createRequest('de'), HttpKernelInterface::SUB_REQUEST);
                $locales[] = $service->getLocale();
            });
        });

        $response = $kernel->handle($this->createRequest('fr'));
        $response->sendContent();

        $this->assertSame(['fr', 'de', 'fr'], $locales);
        $this->assertSame('en', $service->getLocale());
    }

    public function testStreamedResponseWithoutCallbackIsIgnored()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $kernel = $this->createHttpKernel($service, static fn () => new StreamedResponse());

        $response = $kernel->handle($this->createRequest('fr'));

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertNull($response->getCallback());
        $this->assertSame('en', $service->getLocale());
    }

    public function testStoredLocalesOfAnUnfinishedSubRequestAreNotRestoredForAnotherRequest()
    {
        $this->localeAwareService->expects($this->never())->method('setLocale');

        $service = $this->createLocaleAwareService();
        $listener = new LocaleAwareListener(new \ArrayIterator([$service]), $this->requestStack);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $request = $this->createRequest('fr');
        $this->requestStack->push($request);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        // the sub-request ends without kernel.finish_request
        $subRequest = $this->createRequest('fr');
        $this->requestStack->push($subRequest);
        $listener->onKernelRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
        $this->requestStack->pop();
        $this->requestStack->pop();

        $mainRequest = $this->createRequest('de');
        $subRequestId = spl_object_id($subRequest);
        unset($request, $subRequest);

        $this->requestStack->push($mainRequest);
        $listener->onKernelRequest(new RequestEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST));

        // a sub-request that ends before the listener runs, for example on a routing 404
        $requests = [];
        do {
            $requests[] = $request = $this->createRequest('de');
        } while ($subRequestId !== spl_object_id($request) && \count($requests) < 100);
        $this->assertSame($subRequestId, spl_object_id($request));

        $this->requestStack->push($request);
        $listener->onKernelFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));

        $this->assertSame('de', $service->getLocale());
    }

    private function createRequest(string $locale): Request
    {
        $request = new Request();
        $request->setLocale($locale);

        return $request;
    }

    private function createLocaleAwareService(): LocaleAwareInterface
    {
        return new class implements LocaleAwareInterface {
            private string $locale = 'en';

            public function setLocale(string $locale): void
            {
                $this->locale = $locale;
            }

            public function getLocale(): string
            {
                return $this->locale;
            }
        };
    }

    private function createHttpKernel(LocaleAwareInterface $service, callable $controller): HttpKernel
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new LocaleAwareListener(new \ArrayIterator([$service]), $this->requestStack));

        $resolver = $this->createStub(ControllerResolverInterface::class);
        $resolver->method('getController')->willReturn($controller);

        $argumentResolver = $this->createStub(ArgumentResolverInterface::class);
        $argumentResolver->method('getArguments')->willReturnCallback(static fn (Request $request) => [$request]);

        return new HttpKernel($dispatcher, $resolver, $this->requestStack, $argumentResolver);
    }
}
