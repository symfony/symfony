<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Exception;

/**
 * Thrown when the connection is lost after the whole message was sent, so that the server may have accepted it.
 *
 * Sending the message again can deliver it twice.
 */
class UnconfirmedDeliveryException extends TransportException
{
}
