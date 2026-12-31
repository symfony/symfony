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

use Symfony\Component\Notifier\Channel\InboxChannel;
use Symfony\Component\Notifier\Command\InboxPruneCommand;
use Symfony\Component\Notifier\Inbox\DoctrineDbalInbox;
use Symfony\Component\Notifier\Inbox\InboxInterface;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('notifier.inbox.doctrine_dbal', DoctrineDbalInbox::class)
            ->args([
                abstract_arg('DBAL connection'),
                abstract_arg('table name'),
                service('clock')->nullOnInvalid(),
            ])

        ->alias('notifier.inbox', 'notifier.inbox.doctrine_dbal')
        ->alias(InboxInterface::class, 'notifier.inbox')

        ->set('notifier.channel.inbox', InboxChannel::class)
            ->args([service('notifier.inbox')])
            ->tag('notifier.channel', ['channel' => 'inbox'])

        ->set('console.command.notifier_inbox_prune', InboxPruneCommand::class)
            ->args([service('notifier.inbox')])
            ->tag('console.command')
    ;
};
