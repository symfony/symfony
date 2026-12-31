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
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;

/**
 * Adds the table of the {@see DoctrineResetPasswordRequestStorage} to the Doctrine schema.
 */
class ResetPasswordDoctrineSchemaListener extends AbstractSchemaListener
{
    /**
     * @param iterable<mixed, ResetPasswordRequestStorageInterface> $storages
     */
    public function __construct(
        private readonly iterable $storages,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if ($this->isPartialSchemaOperation($event)) {
            return;
        }

        $connection = $event->getEntityManager()->getConnection();
        $schema = $event->getSchema();

        foreach ($this->storages as $storage) {
            if (!$storage instanceof DoctrineResetPasswordRequestStorage) {
                continue;
            }

            $isSameDatabaseChecker = $this->getIsSameDatabaseChecker($connection);
            $schema = $this->filterSchemaChanges($schema, $connection, static fn () => $storage->configureSchema($schema, $connection, $isSameDatabaseChecker));
        }

        if (method_exists($schema, 'edit') && method_exists($event, 'setSchema')) {
            $event->setSchema($schema);
        }
    }
}
