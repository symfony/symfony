<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Marks the messages that notify about the failure of another message.
 *
 * @internal
 */
final class FailureNotificationStamp implements StampInterface
{
}
