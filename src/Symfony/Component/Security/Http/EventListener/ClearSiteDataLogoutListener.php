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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Handler for Clear-Site-Data header during logout.
 *
 * @author Max Beckers <beckers.maximilian@gmail.com>
 *
 * @final
 */
class ClearSiteDataLogoutListener implements EventSubscriberInterface
{
    private const HEADER_NAME = 'Clear-Site-Data';

    private \WeakMap $pendingRequests;

    /**
     * @param string[] $cookieValue The value for the Clear-Site-Data header.
     *                              Can be '*' or a subset of 'cache', 'cookies', 'storage', 'clientHints', 'executionContexts', 'prefetchCache', 'prerenderCache'.
     */
    public function __construct(private readonly array $cookieValue)
    {
        $this->pendingRequests = new \WeakMap();
    }

    public function onLogout(LogoutEvent $event): void
    {
        if (!$response = $event->getResponse()) {
            // the controller of the logout route builds the response, see onKernelResponse()
            $this->pendingRequests[$event->getRequest()] = true;

            return;
        }

        $this->setHeader($response);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!isset($this->pendingRequests[$request = $event->getRequest()])) {
            return;
        }

        unset($this->pendingRequests[$request]);
        $this->setHeader($event->getResponse());
    }

    private function setHeader(Response $response): void
    {
        if (!$response->headers->has(static::HEADER_NAME)) {
            $response->headers->set(static::HEADER_NAME, implode(', ', array_map(static fn ($v): string => '"'.$v.'"', $this->cookieValue)));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => 'onLogout',
        ];
    }
}
