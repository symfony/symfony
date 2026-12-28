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
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequest;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;

#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineResetPasswordRequestStorageTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private Connection $connection;
    private DoctrineResetPasswordRequestStorage $storage;

    public static function setUpBeforeClass(): void
    {
        if (!interface_exists(ResetPasswordRequestStorageInterface::class)) {
            self::markTestSkipped('This test requires symfony/security-core 8.3 or higher.');
        }
    }

    protected function setUp(): void
    {
        $this->connection = $this->createConnection();
        $this->storage = new DoctrineResetPasswordRequestStorage($this->connection);

        $schema = $this->storage->configureSchema(new Schema(), $this->connection, static fn () => true);
        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    public function testASavedRequestCanBeFound()
    {
        $request = $this->createRequest('jane', self::NOW);
        $this->storage->save($request);
        $this->storage->save($this->createRequest('john', self::NOW));

        $this->assertEquals($request, $this->storage->find($request->selector));
    }

    public function testARequestIsNotSavedWhenItsSelectorIsAlreadyUsed()
    {
        $this->assertTrue($this->storage->save($request = $this->createRequest('jane', self::NOW)));

        $this->connection->beginTransaction();
        $this->assertFalse($this->storage->save(new ResetPasswordRequest($request->selector, 'jane', str_repeat('x', 88), self::NOW, self::NOW + 7200)));
        $this->assertTrue($this->storage->save($john = $this->createRequest('john', self::NOW)));
        $this->connection->commit();

        $this->assertEquals($request, $this->storage->findLatest('jane'));
        $this->assertEquals($john, $this->storage->findLatest('john'));
    }

    public function testFindReturnsNullForAnUnknownSelector()
    {
        $this->storage->save($this->createRequest('jane', self::NOW));

        $this->assertNull($this->storage->find(str_repeat('a', 32)));
    }

    public function testFindLatestReturnsTheLastRequestOfTheUser()
    {
        $this->storage->save($this->createRequest('jane', self::NOW + 10));
        $this->storage->save($latest = $this->createRequest('jane', self::NOW + 20));
        $this->storage->save($this->createRequest('jane', self::NOW));
        $this->storage->save($this->createRequest('john', self::NOW + 30));

        $this->assertEquals($latest, $this->storage->findLatest('jane'));
        $this->assertNull($this->storage->findLatest('jack'));
    }

    public function testRemoveAllOnlyRemovesTheRequestsOfTheUser()
    {
        $this->storage->save($this->createRequest('jane', self::NOW));
        $this->storage->save($this->createRequest('jane', self::NOW + 10));
        $this->storage->save($john = $this->createRequest('john', self::NOW));

        $this->storage->removeAll('jane');

        $this->assertNull($this->storage->findLatest('jane'));
        $this->assertEquals($john, $this->storage->findLatest('john'));
    }

    public function testRequestsAreRemovedAWeekAfterTheirExpiration()
    {
        $this->storage->save($expired = $this->createRequest('jane', self::NOW, 3600));
        $this->storage->save($valid = $this->createRequest('john', self::NOW, 7200));

        $this->storage->save($this->createRequest('jack', self::NOW + 3600 + 7 * 86400));
        $this->assertEquals($expired, $this->storage->find($expired->selector));

        $this->storage->save($this->createRequest('jack', self::NOW + 3601 + 7 * 86400));
        $this->assertNull($this->storage->find($expired->selector));
        $this->assertEquals($valid, $this->storage->find($valid->selector));
    }

    public function testManagersDoNotShareTheRequestsOfTheirUsers()
    {
        $adminStorage = new DoctrineResetPasswordRequestStorage($this->connection, 'admins');
        $this->storage->save($request = $this->createRequest('jane', self::NOW));
        $adminStorage->save($adminRequest = $this->createRequest('jane', self::NOW + 10));

        $this->assertEquals($adminRequest, $adminStorage->find($adminRequest->selector));
        $this->assertNull($this->storage->find($adminRequest->selector));
        $this->assertEquals($adminRequest, $adminStorage->findLatest('jane'));
        $this->assertEquals($request, $this->storage->findLatest('jane'));

        $adminStorage->removeAll('jane');

        $this->assertNull($adminStorage->findLatest('jane'));
        $this->assertEquals($request, $this->storage->findLatest('jane'));
    }

    public function testExpiredRequestsAreRemovedForAllManagers()
    {
        $adminStorage = new DoctrineResetPasswordRequestStorage($this->connection, 'admins');
        $this->storage->save($expired = $this->createRequest('jane', self::NOW, 3600));
        $adminStorage->save($adminExpired = $this->createRequest('jane', self::NOW, 3600));
        $adminStorage->save($valid = $this->createRequest('jane', self::NOW, 7200));

        $this->storage->save($this->createRequest('john', self::NOW + 3601 + 7 * 86400));

        $this->assertNull($this->storage->find($expired->selector));
        $this->assertNull($adminStorage->find($adminExpired->selector));
        $this->assertEquals($valid, $adminStorage->find($valid->selector));
    }

    public function testRequestsCanExpireAfterJanuary2038()
    {
        if (4 === \PHP_INT_SIZE) {
            $this->markTestSkipped('This test requires 64-bit integers.');
        }

        $this->storage->save($request = $this->createRequest('jane', 2 ** 31 + 1));

        $this->assertEquals($request, $this->storage->find($request->selector));
    }

    public function testTheUserAndTheExpiryTimeAreIndexed()
    {
        $table = $this->storage->configureSchema(new Schema(), $this->connection, static fn () => true)->getTable('reset_password_token');

        $this->assertTrue($table->hasIndex('reset_password_token_user_idx'));
        $this->assertTrue($table->hasIndex('reset_password_token_expiry_idx'));
    }

    public function testConfigureSchemaKeepsAnExistingTable()
    {
        $schema = $this->storage->configureSchema(new Schema(), $this->connection, static fn () => true);

        $this->assertSame($schema, $this->storage->configureSchema($schema, $this->connection, static fn () => true));
    }

    public function testConfigureSchemaSkipsTheConnectionsOfOtherDatabases()
    {
        $otherConnection = $this->createConnection();

        $schema = $this->storage->configureSchema(new Schema(), $otherConnection, static fn () => false);
        $this->assertFalse($schema->hasTable('reset_password_token'));

        $schema = $this->storage->configureSchema(new Schema(), $otherConnection, static fn () => true);
        $this->assertTrue($schema->hasTable('reset_password_token'));
    }

    protected function createConnection(): Connection
    {
        $config = ORMSetup::createConfiguration(true);
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    }

    private function createRequest(string $userIdentifier, int $requestedAt, int $lifetime = 3600): ResetPasswordRequest
    {
        return new ResetPasswordRequest(bin2hex(random_bytes(16)), $userIdentifier, str_repeat('h', 88), $requestedAt, $requestedAt + $lifetime);
    }
}
