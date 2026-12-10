<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Attribute;

/**
 * Runs the class or the method once per environment, the first time the one-time tasks are run after it is deployed.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class AsOneTimeTask
{
    /**
     * @param string                   $id         The id under which the environment remembers the task, of 190 characters at most; it must be unique
     *                                             among the one-time tasks and must never change, as a new id is a new task. The tasks are
     *                                             dispatched in the order of their ids, so that a date prefix as in "2026-12-backfill-titles"
     *                                             keeps them in the order they were written
     * @param array<mixed>|string|null $arguments  The arguments to pass to the task
     * @param string|null              $method     The method to run as the task when the attribute target is a class
     * @param string[]|string|null     $transports One or many transports the message running the task is sent to; the ones of the
     *                                             "scheduler.one_time_tasks.transports" option when null, else the ones Messenger
     *                                             routes the message to
     * @param string[]|string          $env        One or many environments the task is declared in; all of them when empty
     * @param array<mixed>|string      $stamps     One or many Messenger stamps to add to the message running the task, as class names, each optionally mapped to the arguments its constructor takes
     */
    public function __construct(
        public readonly string $id,
        public readonly array|string|null $arguments = null,
        public readonly ?string $method = null,
        public readonly array|string|null $transports = null,
        public readonly array|string $env = [],
        public readonly array|string $stamps = [],
    ) {
    }
}
