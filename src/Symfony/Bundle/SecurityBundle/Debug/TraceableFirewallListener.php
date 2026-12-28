<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Debug;

use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Bundle\SecurityBundle\Security\FirewallContext;
use Symfony\Bundle\SecurityBundle\Security\LazyFirewallContext;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticatorManagerListener;
use Symfony\Component\Security\Http\Firewall\FirewallListenerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Firewall collecting called security listeners and authenticators.
 *
 * @author Robin Chalas <robin.chalas@gmail.com>
 */
final class TraceableFirewallListener extends FirewallListener implements ResetInterface
{
    private array $wrappedListeners = [];
    private ?TraceableAuthenticatorManagerListener $authenticatorManagerListener = null;

    public function getWrappedListeners(): array
    {
        return \array_map(
            static fn (WrappedListener|WrappedLazyListener $listener) => $listener->getInfo(),
            $this->wrappedListeners
        );
    }

    public function getAuthenticatorsInfo(): array
    {
        return $this->authenticatorManagerListener?->getAuthenticatorsInfo() ?? [];
    }

    public function reset(): void
    {
        $this->wrappedListeners = [];
        $this->authenticatorManagerListener = null;

        parent::reset();
    }

    protected function callListeners(RequestEvent $event, iterable $listeners): void
    {
        $requestListeners = [];
        $contexts = [];
        foreach ($listeners as $listener) {
            if ($listener instanceof LazyFirewallContext) {
                $contextListeners = [];
                $contextWrappedListeners = [];
                $contextAuthenticatorManagerListener = null;

                \Closure::bind(function () use (&$contextListeners, &$contextWrappedListeners, &$contextAuthenticatorManagerListener) {
                    foreach ($this->listeners as $listener) {
                        $contextListeners[] = $listener;
                        if ($listener instanceof TraceableAuthenticatorManagerListener) {
                            $contextAuthenticatorManagerListener ??= $listener;
                        }
                        $contextWrappedListeners[] = $listener instanceof FirewallListenerInterface
                            ? new WrappedLazyListener($listener)
                            : new WrappedListener($listener)
                        ;
                    }
                    $this->listeners = $contextWrappedListeners;
                }, $listener, FirewallContext::class)();

                $this->authenticatorManagerListener ??= $contextAuthenticatorManagerListener;
                $this->wrappedListeners = array_merge($this->wrappedListeners, $contextWrappedListeners);

                $contexts[] = [$listener, $contextListeners];
                $requestListeners[] = $listener;
            } else {
                if ($listener instanceof TraceableAuthenticatorManagerListener) {
                    $this->authenticatorManagerListener ??= $listener;
                }
                $wrappedListener = $listener instanceof FirewallListenerInterface
                    ? new WrappedLazyListener($listener)
                    : new WrappedListener($listener)
                ;
                $this->wrappedListeners[] = $wrappedListener;

                $requestListeners[] = $wrappedListener;
            }
        }

        try {
            foreach ($requestListeners as $listener) {
                if (!$listener instanceof FirewallListenerInterface) {
                    $listener($event);
                } elseif (false !== $listener->supports($event->getRequest())) {
                    $listener->authenticate($event);
                }

                if ($event->hasResponse()) {
                    break;
                }
            }
        } finally {
            // The contexts outlive the request: put their listeners back so that the next request does not wrap the wrapped ones.
            // Listeners that run lazily keep their wrapper, the contexts captured them when they were called.
            foreach ($contexts as [$context, $contextListeners]) {
                \Closure::bind(function () use ($contextListeners) {
                    $this->listeners = $contextListeners;
                }, $context, FirewallContext::class)();
            }
        }
    }
}
