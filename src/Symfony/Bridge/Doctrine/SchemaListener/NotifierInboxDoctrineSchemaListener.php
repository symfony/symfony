<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\SchemaListener;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Symfony\Component\Notifier\Inbox\DoctrineDbalInbox;
use Symfony\Component\Notifier\Inbox\InboxInterface;

/**
 * Adds the table of the Notifier inbox to the Doctrine schema.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class NotifierInboxDoctrineSchemaListener extends AbstractSchemaListener
{
    public function __construct(
        private readonly InboxInterface $inbox,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if (!$this->inbox instanceof DoctrineDbalInbox || $this->isPartialSchemaOperation($event)) {
            return;
        }

        $connection = $event->getEntityManager()->getConnection();
        $schema = $event->getSchema();
        $isSameDatabaseChecker = $this->getIsSameDatabaseChecker($connection);
        $schema = $this->filterSchemaChanges($schema, $connection, fn () => $this->inbox->configureSchema($schema, $connection, $isSameDatabaseChecker));

        if (method_exists($schema, 'edit') && method_exists($event, 'setSchema')) {
            $event->setSchema($schema);
        }
    }
}
