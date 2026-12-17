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
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Handler for clearing invalidating the current session.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 *
 * @final
 */
class SessionLogoutListener implements EventSubscriberInterface
{
    /**
     * @param bool $invalidate Set to false to keep the attributes of the session and only change its id
     */
    public function __construct(
        private readonly bool $invalidate = true,
    ) {
    }

    public function onLogout(LogoutEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();

        // The native storage can only destroy a session that PHP has open
        if ($request->hasPreviousSession() && \PHP_SESSION_ACTIVE !== session_status()) {
            $session->start();
        }

        if ($this->invalidate) {
            $session->invalidate();
        } else {
            $session->migrate(true);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => 'onLogout',
        ];
    }
}
