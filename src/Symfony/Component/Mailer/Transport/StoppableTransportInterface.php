<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport;

interface StoppableTransportInterface extends TransportInterface
{
    /**
     * Closes open connections so the transport can reconnect on the next send.
     */
    public function stop(): void;
}
