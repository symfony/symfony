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

use Symfony\Bridge\Doctrine\SchemaListener\ResetPasswordDoctrineSchemaListener;
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordTokenManager;
use Symfony\Component\Security\Core\Signature\SignatureHasher;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('security.reset_password.token_manager', ResetPasswordTokenManager::class)
            ->abstract()
            ->args([
                abstract_arg('user provider'),
                abstract_arg('request storage'),
                abstract_arg('signature hasher'),
                abstract_arg('lifetime'),
                abstract_arg('throttle limit'),
                service('clock')->nullOnInvalid(),
            ])

        ->set('security.reset_password.signature_hasher', SignatureHasher::class)
            ->abstract()
            ->args([
                service('property_accessor'),
                abstract_arg('signature properties'),
                abstract_arg('secret'),
                null,
                null,
                service('clock')->nullOnInvalid(),
                abstract_arg('purpose'),
            ])

        ->set('security.reset_password.doctrine_storage', DoctrineResetPasswordRequestStorage::class)
            ->abstract()
            ->args([
                service('database_connection'),
                abstract_arg('manager name'),
            ])

        ->set('security.reset_password.doctrine_schema_listener', ResetPasswordDoctrineSchemaListener::class)
            ->args([
                abstract_arg('request storages'),
            ])
            ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema'])
    ;
};
