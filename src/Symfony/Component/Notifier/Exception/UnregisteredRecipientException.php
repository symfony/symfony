<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Exception;

/**
 * Thrown when the provider reports that the recipient no longer exists, so that no message can reach it anymore.
 */
class UnregisteredRecipientException extends TransportException
{
}
