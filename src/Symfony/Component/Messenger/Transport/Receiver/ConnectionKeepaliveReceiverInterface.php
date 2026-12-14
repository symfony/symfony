<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Transport\Receiver;

/**
 * A receiver whose keepalive applies to its connection, so that the worker
 * fetches each message of a batch only when it is ready to handle it.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
interface ConnectionKeepaliveReceiverInterface extends KeepaliveReceiverInterface
{
}
