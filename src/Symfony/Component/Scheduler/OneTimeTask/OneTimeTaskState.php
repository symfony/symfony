<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\OneTimeTask;

/**
 * The states of a one-time task that has a record; a task with no record is pending.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
enum OneTimeTaskState: string
{
    /**
     * The message running the task was dispatched, and its outcome is not known yet.
     */
    case Dispatched = 'dispatched';

    /**
     * The task ran successfully.
     */
    case Done = 'done';

    /**
     * The task ran, failed and is not retried anymore; a task whose message could not be dispatched is still pending.
     */
    case Failed = 'failed';

    /**
     * The task was recorded as not needed in this environment, without running it.
     */
    case Skipped = 'skipped';
}
