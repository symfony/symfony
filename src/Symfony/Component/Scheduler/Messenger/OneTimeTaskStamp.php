<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Marks the message that runs a one-time task, so that the outcome of handling it is recorded for that task.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class OneTimeTaskStamp implements StampInterface
{
    public function __construct(
        public readonly string $id,
    ) {
    }
}
