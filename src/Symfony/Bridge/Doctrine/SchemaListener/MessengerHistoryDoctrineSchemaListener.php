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
use Symfony\Component\Messenger\Bridge\Doctrine\History\DoctrineHistoryStore;

/**
 * Adds the table of the Messenger history to the Doctrine schema.
 */
class MessengerHistoryDoctrineSchemaListener extends AbstractSchemaListener
{
    public function __construct(
        private readonly object $store,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if (!$this->store instanceof DoctrineHistoryStore || $this->isPartialSchemaOperation($event)) {
            return;
        }

        $connection = $event->getEntityManager()->getConnection();
        $store = $this->store;
        $isSameDatabaseChecker = $this->getIsSameDatabaseChecker($connection);
        $schema = $this->filterSchemaChanges($event->getSchema(), $connection, static fn () => $store->configureSchema($event->getSchema(), $connection, $isSameDatabaseChecker));

        if (method_exists($schema, 'edit') && method_exists($event, 'setSchema')) {
            $event->setSchema($schema);
        }
    }
}
