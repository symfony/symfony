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
use Symfony\Component\Scheduler\OneTimeTask\Store\DoctrineDbalStore;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

/**
 * Adds the table of the one-time tasks of the Scheduler to the Doctrine schema.
 */
final class SchedulerOneTimeTaskStoreSchemaListener extends AbstractSchemaListener
{
    public function __construct(
        private readonly OneTimeTaskStoreInterface $store,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if (!$this->store instanceof DoctrineDbalStore || $this->isPartialSchemaOperation($event)) {
            return;
        }

        $store = $this->store;
        $connection = $event->getEntityManager()->getConnection();
        $schema = $event->getSchema();
        $isSameDatabaseChecker = $this->getIsSameDatabaseChecker($connection);

        $schema = $this->filterSchemaChanges($schema, $connection, static fn () => $store->configureSchema($schema, $connection, $isSameDatabaseChecker));

        if (method_exists($schema, 'edit') && method_exists($event, 'setSchema')) {
            $event->setSchema($schema);
        }
    }
}
