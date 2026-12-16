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
    private $invalidate;

    /**
     * @param bool $invalidate Set to false to keep the attributes of the session and only change its id
     */
    public function __construct(bool $invalidate = true)
    {
        $this->invalidate = $invalidate;
    }

    public function onLogout(LogoutEvent $event): void
    {
        if (!$event->getRequest()->hasSession()) {
            return;
        }

        if ($this->invalidate) {
            $event->getRequest()->getSession()->invalidate();
        } else {
            $event->getRequest()->getSession()->migrate(true);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => 'onLogout',
        ];
    }
}
