<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ExpectUserDeprecationMessageTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Firewall;
use Symfony\Component\Security\Http\Firewall\AbstractListener;
use Symfony\Component\Security\Http\Firewall\ExceptionListener;
use Symfony\Component\Security\Http\Firewall\FirewallListenerInterface;
use Symfony\Component\Security\Http\FirewallMapInterface;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface as ContractsEventDispatcherInterface;

class FirewallTest extends TestCase
{
    use ExpectUserDeprecationMessageTrait;

    public function testOnKernelRequestRegistersExceptionListener()
    {
        $dispatcher = new EventDispatcher();

        $listener = $this->createMock(ExceptionListener::class);
        $listener
            ->expects($this->once())
            ->method('register')
            ->with($this->equalTo($dispatcher))
        ;

        $request = new Request();

        $map = $this->createMock(FirewallMapInterface::class);
        $map
            ->expects($this->once())
            ->method('getListeners')
            ->with($this->equalTo($request))
            ->willReturn([[], $listener, null])
        ;

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $firewall = new Firewall($map, $dispatcher);
        $firewall->onKernelRequest($event);
    }

    public function testExceptionListenerOfAnUnfinishedRequestIsRemovedOnReset()
    {
        $entryPoint = $this->createStub(AuthenticationEntryPointInterface::class);
        $entryPoint->method('start')->willReturn(new RedirectResponse('/login'));
        $exceptionListener = new ExceptionListener(new TokenStorage(), new AuthenticationTrustResolver(), new HttpUtils(), 'main', $entryPoint);

        $map = $this->createStub(FirewallMapInterface::class);
        $map->method('getListeners')->willReturn([[], $exceptionListener, null]);

        $dispatcher = new EventDispatcher();
        $firewall = new Firewall($map, $dispatcher);
        $dispatcher->addSubscriber($firewall);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $dispatcher->dispatch(new RequestEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST), KernelEvents::REQUEST);
        $firewall->reset();

        $event = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new AccessDeniedException());
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

        $this->assertFalse($event->hasResponse());
    }

    public function testDispatcherMustBeAbleToRegisterListeners()
    {
        $dispatcher = new class implements ContractsEventDispatcherInterface {
            public function dispatch(object $event, ?string $eventName = null): object
            {
                return $event;
            }
        };

        $this->expectException(\TypeError::class);

        new Firewall($this->createStub(FirewallMapInterface::class), $dispatcher);
    }

    public function testOnKernelRequestStopsWhenThereIsAResponse()
    {
        $listener = new class extends AbstractListener {
            public int $callCount = 0;

            public function supports(Request $request): ?bool
            {
                return true;
            }

            public function authenticate(RequestEvent $event): void
            {
                ++$this->callCount;
            }
        };

        $map = $this->createMock(FirewallMapInterface::class);
        $map
            ->expects($this->once())
            ->method('getListeners')
            ->willReturn([[$listener, $listener], null, null])
        ;

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST);
        $event->setResponse(new Response());

        $firewall = new Firewall($map, new EventDispatcher());
        $firewall->onKernelRequest($event);

        $this->assertSame(1, $listener->callCount);
    }

    public function testOnKernelRequestWithSubRequest()
    {
        $map = $this->createMock(FirewallMapInterface::class);
        $map
            ->expects($this->never())
            ->method('getListeners')
        ;

        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::SUB_REQUEST
        );

        $firewall = new Firewall($map, new EventDispatcher());
        $firewall->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testFirewallListenersAreCalled()
    {
        $calledListeners = [];

        $firewallListener = new class($calledListeners) implements FirewallListenerInterface {
            public function __construct(private array &$calledListeners)
            {
            }

            public function supports(Request $request): ?bool
            {
                return true;
            }

            public function authenticate(RequestEvent $event): void
            {
                $this->calledListeners[] = 'firewallListener';
            }

            public static function getPriority(): int
            {
                return 0;
            }
        };
        $callableFirewallListener = new class($calledListeners) extends AbstractListener {
            public function __construct(private array &$calledListeners)
            {
            }

            public function supports(Request $request): ?bool
            {
                return true;
            }

            public function authenticate(RequestEvent $event): void
            {
                $this->calledListeners[] = 'callableFirewallListener';
            }
        };

        $request = new Request();

        $map = $this->createMock(FirewallMapInterface::class);
        $map
            ->expects($this->once())
            ->method('getListeners')
            ->with($this->equalTo($request))
            ->willReturn([[$firewallListener, $callableFirewallListener], null, null])
        ;

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $firewall = new Firewall($map, new EventDispatcher());
        $firewall->onKernelRequest($event);

        $this->assertSame(['firewallListener', 'callableFirewallListener'], $calledListeners);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testCallableListenersAreCalled()
    {
        $calledListeners = [];

        $callableListener = static function () use (&$calledListeners) { $calledListeners[] = 'callableListener'; };

        $request = new Request();

        $map = $this->createMock(FirewallMapInterface::class);
        $map
            ->expects($this->once())
            ->method('getListeners')
            ->with($this->equalTo($request))
            ->willReturn([[$callableListener], null, null])
        ;

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $firewall = new Firewall($map, new EventDispatcher());

        $this->expectUserDeprecationMessage('Since symfony/security-http 7.4: Using a callable as firewall listener is deprecated, extend "Symfony\Component\Security\Http\Firewall\AbstractListener" or implement "Symfony\Component\Security\Http\Firewall\FirewallListenerInterface" instead.');
        $firewall->onKernelRequest($event);

        $this->assertSame(['callableListener'], $calledListeners);
    }
}
