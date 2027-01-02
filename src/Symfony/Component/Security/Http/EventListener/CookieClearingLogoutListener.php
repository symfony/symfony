<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * This listener clears the passed cookies when a user logs out.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 *
 * @final
 */
class CookieClearingLogoutListener implements EventSubscriberInterface
{
    private \WeakMap $pendingRequests;

    /**
     * @param array $cookies An array of cookies (keys are names, values contain path and domain) to unset
     */
    public function __construct(
        private array $cookies,
    ) {
        $this->pendingRequests = new \WeakMap();
    }

    public function onLogout(LogoutEvent $event): void
    {
        if (!$response = $event->getResponse()) {
            // the controller of the logout route builds the response, see onKernelResponse()
            $this->pendingRequests[$event->getRequest()] = true;

            return;
        }

        $this->clearCookies($event->getRequest(), $response);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!isset($this->pendingRequests[$request = $event->getRequest()])) {
            return;
        }

        unset($this->pendingRequests[$request]);
        $this->clearCookies($request, $event->getResponse());
    }

    private function clearCookies(Request $request, Response $response): void
    {
        foreach ($this->cookies as $cookieName => $cookieData) {
            // browsers reject SameSite=None, Partitioned and prefixed cookies without the "Secure" attribute, also to clear them
            $secure = ($cookieData['secure'] ?? false) || $request->isSecure();
            $response->headers->setCookie(new Cookie($cookieName, null, 1, $cookieData['path'], $cookieData['domain'], $secure ?: null, true, false, $cookieData['samesite'] ?? null, $cookieData['partitioned'] ?? false));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => ['onLogout', -255],
        ];
    }
}
