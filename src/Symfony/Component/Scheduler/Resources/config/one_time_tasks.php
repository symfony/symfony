<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\Scheduler\Command\DebugOneTimeTasksCommand;
use Symfony\Component\Scheduler\Command\RunOneTimeTasksCommand;
use Symfony\Component\Scheduler\EventListener\OneTimeTaskListener;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskMiddleware;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('scheduler.one_time_task.runner', OneTimeTaskRunner::class)
            ->args([
                abstract_arg('The messages running the tasks, keyed by task id'),
                service('scheduler.one_time_task.store'),
                service('messenger.default_bus'),
                service('clock'),
            ])
        ->set('scheduler.one_time_task.listener', OneTimeTaskListener::class)
            ->args([
                service('scheduler.one_time_task.store'),
                service('clock'),
            ])
            ->tag('kernel.event_subscriber')
        ->set('scheduler.one_time_task.middleware', OneTimeTaskMiddleware::class)
            ->args([
                service('scheduler.one_time_task.store'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('messenger.middleware', ['bus' => '*'])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('console.command.scheduler_run_one_time_tasks', RunOneTimeTasksCommand::class)
            ->args([
                service('scheduler.one_time_task.runner'),
            ])
            ->tag('console.command')
        ->set('console.command.scheduler_debug_one_time_tasks', DebugOneTimeTasksCommand::class)
            ->args([
                service('scheduler.one_time_task.runner'),
                service('scheduler.one_time_task.store'),
            ])
            ->tag('console.command')
    ;
};
