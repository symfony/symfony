<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\Security\ResetPassword;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[Group('integration')]
#[RequiresPhpExtension('pdo_pgsql')]
class DoctrineResetPasswordRequestStoragePostgresTest extends DoctrineResetPasswordRequestStorageTest
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (!getenv('POSTGRES_HOST')) {
            self::markTestSkipped('Missing POSTGRES_HOST env variable');
        }
    }

    protected function createConnection(): Connection
    {
        $config = ORMSetup::createConfiguration(true);
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => getenv('POSTGRES_HOST'), 'user' => 'postgres', 'password' => 'password'], $config);
        $connection->executeStatement('DROP TABLE IF EXISTS reset_password_token');

        return $connection;
    }
}
