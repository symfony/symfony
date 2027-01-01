<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Tests\Transport;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection as DBALConnection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDB1060Platform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Query\ForUpdate\ConflictResolutionMode;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\NamedObject;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;

class ConnectionTest extends TestCase
{
    public function testGetAMessageWillChangeItsStatus()
    {
        $queryBuilder = $this->getQueryBuilderStub();
        $driverConnection = $this->getDBALConnection();
        $stmt = $this->getGetResultMock([
            'id' => 1,
            'body' => '{"message":"Hi"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
        ]);

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('');
        $queryBuilder
            ->method('getParameters')
            ->willReturn([]);
        $queryBuilder
            ->method('getParameterTypes')
            ->willReturn([]);
        $driverConnection
            ->method('executeQuery')
            ->willReturn($stmt);
        $driverConnection
            ->method('executeStatement')
            ->willReturn(1);

        $connection = new Connection([], $driverConnection);
        $doctrineEnvelope = $connection->get();
        $this->assertEquals(1, $doctrineEnvelope[0]['id']);
        $this->assertEquals('{"message":"Hi"}', $doctrineEnvelope[0]['body']);
        $this->assertEquals(['type' => DummyMessage::class], $doctrineEnvelope[0]['headers']);
    }

    public function testGetWithNoPendingMessageWillReturnNull()
    {
        $queryBuilder = $this->getQueryBuilderStub();
        $driverConnection = $this->getDBALConnection(true);
        $stmt = $this->getGetResultMock(false);

        $queryBuilder
            ->method('getParameters')
            ->willReturn([]);
        $queryBuilder
            ->method('getParameterTypes')
            ->willReturn([]);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('SELECT FOR UPDATE');
        $driverConnection->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $driverConnection->expects($this->never())
            ->method('update');
        $driverConnection
            ->method('executeQuery')
            ->willReturn($stmt);

        $connection = new Connection([], $driverConnection);
        $doctrineEnvelope = $connection->get();
        $this->assertNull($doctrineEnvelope);
    }

    public function testGetWithSkipLockedWithForUpdateMethod()
    {
        $queryBuilder = $this->getQueryBuilderMock();
        $driverConnection = $this->getDBALConnection(true);
        $stmt = $this->getGetResultMock(false);

        $queryBuilder
            ->method('getParameters')
            ->willReturn([]);
        $queryBuilder
            ->method('getParameterTypes')
            ->willReturn([]);
        $queryBuilder
            ->expects($this->once())
            ->method('forUpdate')
            ->with(ConflictResolutionMode::SKIP_LOCKED)
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('SELECT FOR UPDATE SKIP LOCKED');
        $driverConnection->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $driverConnection->expects($this->never())
            ->method('update');
        $driverConnection
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql) use ($stmt) {
                $this->assertStringContainsString('SKIP LOCKED', $sql);

                return $stmt;
            })
        ;

        $connection = new Connection(['skip_locked' => true], $driverConnection);
        $doctrineEnvelope = $connection->get();
        $this->assertNull($doctrineEnvelope);
    }

    public function testGetRethrowsTheCommitExceptionWhenTheTransactionIsNoLongerActive()
    {
        $queryBuilder = $this->getQueryBuilderStub();
        $driverConnection = $this->getDBALConnection(true);
        $stmt = $this->getGetResultMock(false);
        $exception = $this->createStub(DBALException::class);

        $queryBuilder
            ->method('getParameters')
            ->willReturn([]);
        $queryBuilder
            ->method('getParameterTypes')
            ->willReturn([]);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('SELECT FOR UPDATE');
        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $driverConnection
            ->method('executeQuery')
            ->willReturn($stmt);
        $driverConnection
            ->method('commit')
            ->willThrowException($exception);
        $driverConnection
            ->method('isTransactionActive')
            ->willReturn(false);
        $driverConnection->expects($this->never())
            ->method('rollBack');

        $connection = new Connection([], $driverConnection);

        $this->expectExceptionObject($exception);
        $connection->get();
    }

    public function testCloseIfDisconnectedClosesADeadConnection()
    {
        $driverConnection = $this->getDBALConnection(true);
        $driverConnection->method('executeQuery')->willThrowException($this->createStub(DBALException::class));
        $driverConnection->expects($this->once())->method('close');

        $connection = new Connection([], $driverConnection);

        $this->assertTrue($connection->closeIfDisconnected());
    }

    public function testCloseIfDisconnectedKeepsAWorkingConnection()
    {
        $driverConnection = $this->getDBALConnection(true);
        $driverConnection->expects($this->once())->method('executeQuery')->willReturn($this->createStub(Result::class));
        $driverConnection->expects($this->never())->method('close');

        $connection = new Connection([], $driverConnection);

        $this->assertFalse($connection->closeIfDisconnected());
    }

    public function testItThrowsATransportExceptionIfItCannotAcknowledgeMessage()
    {
        $this->expectException(TransportException::class);
        $driverConnection = $this->getDBALConnection();
        $driverConnection->method('delete')->willThrowException($this->createStub(DBALException::class));

        $connection = new Connection([], $driverConnection);
        $connection->ack('dummy_id');
    }

    public function testItThrowsATransportExceptionIfItCannotKeepAcknowledgedMessage()
    {
        $driverConnection = $this->getDBALConnection();
        $exception = $this->createStub(DBALException::class);
        $driverConnection->method('update')->willThrowException($exception);
        $connection = new Connection(['delete_after_ack' => false], $driverConnection);

        $this->expectException(TransportException::class);
        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->ack('dummy_id');
    }

    public function testItThrowsATransportExceptionIfItCannotRejectMessage()
    {
        $this->expectException(TransportException::class);
        $driverConnection = $this->getDBALConnection();
        $driverConnection->method('delete')->willThrowException($this->createStub(DBALException::class));

        $connection = new Connection([], $driverConnection);
        $connection->reject('dummy_id');
    }

    public function testSend()
    {
        $queryBuilder = $this->getQueryBuilderMock();
        $driverConnection = $this->getDBALConnection(true);

        $driverConnection->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('insert')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('values')
            ->with([
                'body' => '?',
                'headers' => '?',
                'queue_name' => '?',
                'created_at' => '?',
                'available_at' => '?',
            ])
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('getSQL')
            ->willReturn('INSERT');

        $driverConnection->expects($this->once())
            ->method('beginTransaction');

        $driverConnection->expects($this->once())
            ->method('executeStatement')
            ->with('INSERT')
            ->willReturn(1);

        $driverConnection->expects($this->once())
            ->method('lastInsertId')
            ->willReturn('1');

        $driverConnection->expects($this->once())
            ->method('commit');

        $connection = new Connection([], $driverConnection);
        $id = $connection->send('test', []);

        self::assertSame('1', $id);
    }

    public function testSendLastInsertIdReturnsInteger()
    {
        $queryBuilder = $this->getQueryBuilderMock();
        $driverConnection = $this->getDBALConnection(true);

        $driverConnection->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('insert')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('values')
            ->with([
                'body' => '?',
                'headers' => '?',
                'queue_name' => '?',
                'created_at' => '?',
                'available_at' => '?',
            ])
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('getSQL')
            ->willReturn('INSERT');

        $driverConnection->expects($this->once())
            ->method('beginTransaction');

        $driverConnection->expects($this->once())
            ->method('executeStatement')
            ->with('INSERT')
            ->willReturn(1);

        $driverConnection->expects($this->once())
            ->method('lastInsertId')
            ->willReturn(1);

        $driverConnection->expects($this->once())
            ->method('commit');

        $connection = new Connection([], $driverConnection);
        $id = $connection->send('test', []);

        self::assertSame('1', $id);
    }

    public function testKeepalive()
    {
        $queryBuilder = $this->getQueryBuilderMock();
        $driverConnection = $this->getDBALConnection(true);

        $connection = new Connection(['redeliver_timeout' => 30, 'table_name' => 'messenger_messages'], $driverConnection);

        $queryBuilder->expects($this->once())->method('update')->with('messenger_messages')->willReturnSelf();
        $queryBuilder->expects($this->once())->method('set')->with('delivered_at', '?')->willReturnSelf();
        $queryBuilder->expects($this->once())->method('where')->with('id = ?')->willReturnSelf();
        $queryBuilder->expects($this->once())->method('getSQL')->willReturn('UPDATE');

        $driverConnection->expects($this->once())->method('createQueryBuilder')->willReturn($queryBuilder);
        $driverConnection->expects($this->once())->method('executeStatement')->with('UPDATE')->willReturn(1);

        // the keepalive runs from a signal handler that can interrupt the connection between a
        // driver call and its nesting-level update, where a transaction corrupts that state
        $driverConnection->expects($this->never())->method('beginTransaction');
        $driverConnection->expects($this->never())->method('commit');
        $driverConnection->expects($this->never())->method('rollBack');

        $connection->keepalive('1');
    }

    public function testKeepaliveWrapsFailuresInTransportException()
    {
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('update')->willReturnSelf();
        $queryBuilder->method('set')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('getSQL')->willReturn('UPDATE');

        $driverConnection = $this->getDBALConnection(true);
        $driverConnection->method('createQueryBuilder')->willReturn($queryBuilder);
        $driverConnection->method('executeStatement')->willThrowException(new \RuntimeException('No connection.'));

        $driverConnection->expects($this->never())->method('rollBack');

        $connection = new Connection(['redeliver_timeout' => 30, 'table_name' => 'messenger_messages'], $driverConnection);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('No connection.');

        $connection->keepalive('1');
    }

    public function testKeepaliveThrowsExceptionWhenRedeliverTimeoutIsLessThenInterval()
    {
        $driverConnection = $this->getDBALConnection();

        $connection = new Connection(['redeliver_timeout' => 30], $driverConnection);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Doctrine redeliver_timeout (30s) cannot be smaller than the keepalive interval (60s).');

        $connection->keepalive('1', 60);
    }

    public function testSendRethrowsTheCommitExceptionWhenTheTransactionIsNoLongerActive()
    {
        $queryBuilder = $this->getQueryBuilderStub();
        $driverConnection = $this->getDBALConnection(true);
        $exception = $this->createStub(DBALException::class);

        $queryBuilder
            ->method('insert')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('values')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('INSERT');
        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $driverConnection
            ->method('executeStatement')
            ->willReturn(1);
        $driverConnection
            ->method('lastInsertId')
            ->willReturn('1');
        $driverConnection
            ->method('commit')
            ->willThrowException($exception);
        $driverConnection
            ->method('isTransactionActive')
            ->willReturn(false);
        $driverConnection->expects($this->never())
            ->method('rollBack');

        $connection = new Connection([], $driverConnection);

        $this->expectExceptionObject($exception);
        $connection->send('test', []);
    }

    #[DataProvider('provideDelays')]
    public function testSendMakesTheMessageAvailableNoEarlierThanTheDelay(int $delay)
    {
        $beforeSend = new \DateTimeImmutable('UTC');
        $availableAt = $this->getAvailableAtOfSentMessage($delay);
        $afterSend = new \DateTimeImmutable('UTC');

        self::assertGreaterThanOrEqual($beforeSend->modify(\sprintf('+%d milliseconds', $delay)), $availableAt);
        self::assertLessThan($afterSend->modify(\sprintf('+%d milliseconds', $delay + 1000)), $availableAt);
    }

    public static function provideDelays(): iterable
    {
        yield '1ms' => [1];
        yield '500ms' => [500];
        yield '999ms' => [999];
        yield '1000ms' => [1000];
        yield '1001ms' => [1001];
        yield '2500ms' => [2500];
    }

    public function testSendMakesAMessageWithoutDelayAvailableImmediately()
    {
        $availableAt = $this->getAvailableAtOfSentMessage(0);

        self::assertLessThanOrEqual(new \DateTimeImmutable('UTC'), $availableAt);
    }

    private function getAvailableAtOfSentMessage(int $delay): \DateTimeImmutable
    {
        $queryBuilder = $this->getQueryBuilderMock();
        $driverConnection = $this->getDBALConnection(true);

        $driverConnection->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('insert')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('values')
            ->willReturn($queryBuilder);

        $queryBuilder->expects($this->once())
            ->method('getSQL')
            ->willReturn('INSERT');

        $availableAt = null;
        $driverConnection->expects($this->once())
            ->method('executeStatement')
            ->with('INSERT', $this->callback(static function (array $parameters) use (&$availableAt) {
                $availableAt = $parameters[4];

                return true;
            }))
            ->willReturn(1);

        $driverConnection->expects($this->once())
            ->method('lastInsertId')
            ->willReturn('1');

        (new Connection([], $driverConnection))->send('test', [], $delay);

        self::assertInstanceOf(\DateTimeImmutable::class, $availableAt);

        // the column holds seconds, so the fractional part never reaches the database
        return $availableAt->setTime((int) $availableAt->format('H'), (int) $availableAt->format('i'), (int) $availableAt->format('s'));
    }

    private function getDBALConnection(bool $mock = false)
    {
        $driverConnection = $mock ? $this->createMock(DBALConnection::class) : $this->createStub(DBALConnection::class);
        $platform = $this->createStub(AbstractPlatform::class);

        $configuration = $this->createStub(Configuration::class);
        $driverConnection->method('getDatabasePlatform')->willReturn($platform);
        $driverConnection->method('getConfiguration')->willReturn($configuration);

        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaConfig = $this->createStub(SchemaConfig::class);
        $schemaConfig->method('getMaxIdentifierLength')->willReturn(63);
        $schemaConfig->method('getDefaultTableOptions')->willReturn([]);
        $schemaManager->method('createSchemaConfig')->willReturn($schemaConfig);
        $driverConnection->method('createSchemaManager')->willReturn($schemaManager);

        return $driverConnection;
    }

    private function getQueryBuilderMock()
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);

        $queryBuilder->method('select')->willReturn($queryBuilder);
        $queryBuilder->method('update')->willReturn($queryBuilder);
        $queryBuilder->method('from')->willReturn($queryBuilder);
        $queryBuilder->method('set')->willReturn($queryBuilder);
        $queryBuilder->method('where')->willReturn($queryBuilder);
        $queryBuilder->method('andWhere')->willReturn($queryBuilder);
        $queryBuilder->method('orderBy')->willReturn($queryBuilder);
        $queryBuilder->method('setMaxResults')->willReturn($queryBuilder);
        $queryBuilder->method('setParameter')->willReturn($queryBuilder);
        $queryBuilder->method('setParameters')->willReturn($queryBuilder);

        return $queryBuilder;
    }

    private function getQueryBuilderStub()
    {
        $queryBuilder = $this->createStub(QueryBuilder::class);

        $queryBuilder->method('select')->willReturn($queryBuilder);
        $queryBuilder->method('update')->willReturn($queryBuilder);
        $queryBuilder->method('from')->willReturn($queryBuilder);
        $queryBuilder->method('set')->willReturn($queryBuilder);
        $queryBuilder->method('where')->willReturn($queryBuilder);
        $queryBuilder->method('andWhere')->willReturn($queryBuilder);
        $queryBuilder->method('orderBy')->willReturn($queryBuilder);
        $queryBuilder->method('setMaxResults')->willReturn($queryBuilder);
        $queryBuilder->method('setParameter')->willReturn($queryBuilder);
        $queryBuilder->method('setParameters')->willReturn($queryBuilder);

        return $queryBuilder;
    }

    private function getGetResultMock($expectedResult): Result&MockObject
    {
        $stmt = $this->createMock(Result::class);

        $stmt->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn(false === $expectedResult ? [] : [$expectedResult]);

        return $stmt;
    }

    private function getFindResultMock($expectedResult): Result&MockObject
    {
        $stmt = $this->createMock(Result::class);

        $stmt->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn($expectedResult);

        return $stmt;
    }

    #[DataProvider('deleteAfterAckProvider')]
    public function testDeleteAfterAckConfiguration(string $dsn, array $options, bool $expected)
    {
        $this->assertSame($expected, Connection::buildConfiguration($dsn, $options)['delete_after_ack']);
    }

    public static function deleteAfterAckProvider(): iterable
    {
        yield ['doctrine://default', [], true];
        yield ['doctrine://default', ['delete_after_ack' => false], false];
        yield ['doctrine://default?delete_after_ack=false', [], false];
        yield ['doctrine://default?delete_after_ack=0', [], false];
        yield ['doctrine://default?delete_after_ack=true', ['delete_after_ack' => false], true];
        yield ['doctrine://default?delete_after_ack=1', [], true];
    }

    #[DataProvider('buildConfigurationProvider')]
    public function testBuildConfiguration(string $dsn, array $options, string $expectedConnection, string $expectedTableName, int $expectedRedeliverTimeout, string $expectedQueue, bool $expectedAutoSetup)
    {
        $config = Connection::buildConfiguration($dsn, $options);
        $this->assertEquals($expectedConnection, $config['connection']);
        $this->assertEquals($expectedTableName, $config['table_name']);
        $this->assertEquals($expectedRedeliverTimeout, $config['redeliver_timeout']);
        $this->assertEquals($expectedQueue, $config['queue_name']);
        $this->assertEquals($expectedAutoSetup, $config['auto_setup']);
    }

    public static function buildConfigurationProvider(): iterable
    {
        yield 'no options' => [
            'dsn' => 'doctrine://default',
            'options' => [],
            'expectedConnection' => 'default',
            'expectedTableName' => 'messenger_messages',
            'expectedRedeliverTimeout' => 3600,
            'expectedQueue' => 'default',
            'expectedAutoSetup' => true,
        ];

        yield 'test options array' => [
            'dsn' => 'doctrine://default',
            'options' => [
                'table_name' => 'name_from_options',
                'redeliver_timeout' => 1800,
                'queue_name' => 'important',
                'auto_setup' => false,
            ],
            'expectedConnection' => 'default',
            'expectedTableName' => 'name_from_options',
            'expectedRedeliverTimeout' => 1800,
            'expectedQueue' => 'important',
            'expectedAutoSetup' => false,
        ];

        yield 'options from dsn' => [
            'dsn' => 'doctrine://default?table_name=name_from_dsn&redeliver_timeout=1200&queue_name=normal&auto_setup=false',
            'options' => [],
            'expectedConnection' => 'default',
            'expectedTableName' => 'name_from_dsn',
            'expectedRedeliverTimeout' => 1200,
            'expectedQueue' => 'normal',
            'expectedAutoSetup' => false,
        ];

        yield 'options from dsn array wins over options from options' => [
            'dsn' => 'doctrine://default?table_name=name_from_dsn&redeliver_timeout=1200&queue_name=normal&auto_setup=true',
            'options' => [
                'table_name' => 'name_from_options',
                'redeliver_timeout' => 1800,
                'queue_name' => 'important',
                'auto_setup' => false,
            ],
            'expectedConnection' => 'default',
            'expectedTableName' => 'name_from_dsn',
            'expectedRedeliverTimeout' => 1200,
            'expectedQueue' => 'normal',
            'expectedAutoSetup' => true,
        ];

        yield 'options from dsn with falsey boolean' => [
            'dsn' => 'doctrine://default?auto_setup=0',
            'options' => [],
            'expectedConnection' => 'default',
            'expectedTableName' => 'messenger_messages',
            'expectedRedeliverTimeout' => 3600,
            'expectedQueue' => 'default',
            'expectedAutoSetup' => false,
        ];

        yield 'options from dsn with thruthy boolean' => [
            'dsn' => 'doctrine://default?auto_setup=1',
            'options' => [],
            'expectedConnection' => 'default',
            'expectedTableName' => 'messenger_messages',
            'expectedRedeliverTimeout' => 3600,
            'expectedQueue' => 'default',
            'expectedAutoSetup' => true,
        ];
    }

    public function testItThrowsAnExceptionIfAnExtraOptionsInDefined()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown option found: [new_option]. Allowed options are [table_name, queue_name, redeliver_timeout, auto_setup, delete_after_ack]');
        Connection::buildConfiguration('doctrine://default', ['new_option' => 'woops']);
    }

    public function testItThrowsAnExceptionIfAnExtraOptionsInDefinedInDSN()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown option found in DSN: [new_option]. Allowed options are [table_name, queue_name, redeliver_timeout, auto_setup, delete_after_ack]');
        Connection::buildConfiguration('doctrine://default?new_option=woops');
    }

    public function testBuildConfigurationWithInvalidQueryOptions()
    {
        $cases = [
            'redeliver_timeout=1h' => 'Option "redeliver_timeout" of the Doctrine Messenger transport must be an integer.',
            'redeliver_timeout=1.5' => 'Option "redeliver_timeout" of the Doctrine Messenger transport must be an integer.',
            'redeliver_timeout=' => 'Option "redeliver_timeout" of the Doctrine Messenger transport must be an integer.',
            'auto_setup=nope' => 'Option "auto_setup" of the Doctrine Messenger transport must be a boolean.',
        ];

        foreach ($cases as $query => $message) {
            try {
                Connection::buildConfiguration('doctrine://default?'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testBuildConfigurationWithInvalidOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "redeliver_timeout" of the Doctrine Messenger transport must be an integer.');

        Connection::buildConfiguration('doctrine://default', ['redeliver_timeout' => 1.5]);
    }

    public function testFind()
    {
        $queryBuilder = $this->getQueryBuilderMock();
        $driverConnection = $this->getDBALConnection();
        $id = 1;
        $stmt = $this->getFindResultMock([
            'id' => $id,
            'body' => '{"message":"Hi"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
        ]);

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with('m.id = ? and m.queue_name = ?')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('');
        $queryBuilder
            ->method('getParameters')
            ->willReturn([]);
        $driverConnection
            ->method('executeQuery')
            ->willReturn($stmt);

        $connection = new Connection([], $driverConnection);
        $doctrineEnvelope = $connection->find($id);
        $this->assertEquals(1, $doctrineEnvelope['id']);
        $this->assertEquals('{"message":"Hi"}', $doctrineEnvelope['body']);
        $this->assertEquals(['type' => DummyMessage::class], $doctrineEnvelope['headers']);
    }

    public function testFindAcceptsIntegerIds()
    {
        foreach ([1, \PHP_INT_MIN, \PHP_INT_MAX, '00012', '2147483648', '9223372036854775807', '-1', '-9223372036854775808', '009223372036854775807', '-009223372036854775808'] as $id) {
            $queryBuilder = $this->getQueryBuilderStub();
            $driverConnection = $this->getDBALConnection(true);
            $driverConnection->method('createQueryBuilder')->willReturn($queryBuilder);
            $queryBuilder->method('getSQL')->willReturn('');
            $driverConnection->expects($this->once())->method('executeQuery')->with('', [$id, 'default'])->willReturn($this->getFindResultMock([
                'id' => $id,
                'body' => 'message',
                'headers' => '[]',
            ]));

            $message = (new Connection([], $driverConnection))->find($id);

            $this->assertNotNull($message);
            $this->assertSame($id, $message['id']);
        }
    }

    public function testFindReturnsNullForAnInvalidId()
    {
        foreach (['12abc', 'abc', '', '1.5', ' 1', null, '9223372036854775808', '-9223372036854775809', '10000000000000000000', '-10000000000000000000'] as $id) {
            $driverConnection = $this->getDBALConnection(true);
            $driverConnection->expects($this->never())->method('executeQuery');

            $this->assertNull((new Connection([], $driverConnection))->find($id));
        }
    }

    public function testFindAll()
    {
        $queryBuilder = $this->getQueryBuilderStub();
        $driverConnection = $this->getDBALConnection();
        $message1 = [
            'id' => 1,
            'body' => '{"message":"Hi"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
        ];
        $message2 = [
            'id' => 2,
            'body' => '{"message":"Hi again"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
        ];

        $stmt = $this->createMock(Result::class);
        $stmt->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([$message1, $message2]);

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('where')
            ->willReturn($queryBuilder);
        $queryBuilder
            ->method('getSQL')
            ->willReturn('');
        $queryBuilder
            ->method('getParameters')
            ->willReturn([]);
        $queryBuilder
            ->method('getParameterTypes')
            ->willReturn([]);
        $driverConnection
            ->method('executeQuery')
            ->willReturn($stmt);

        $connection = new Connection([], $driverConnection);
        $doctrineEnvelopes = $connection->findAll();

        $this->assertEquals(1, $doctrineEnvelopes[0]['id']);
        $this->assertEquals('{"message":"Hi"}', $doctrineEnvelopes[0]['body']);
        $this->assertEquals(['type' => DummyMessage::class], $doctrineEnvelopes[0]['headers']);

        $this->assertEquals(2, $doctrineEnvelopes[1]['id']);
        $this->assertEquals('{"message":"Hi again"}', $doctrineEnvelopes[1]['body']);
        $this->assertEquals(['type' => DummyMessage::class], $doctrineEnvelopes[1]['headers']);
    }

    #[DataProvider('providePlatformSql')]
    public function testGeneratedSql(AbstractPlatform $platform, string $expectedSql)
    {
        $driverConnection = $this->createMock(DBALConnection::class);
        $driverConnection->method('getDatabasePlatform')->willReturn($platform);
        $driverConnection->method('createQueryBuilder')->willReturnCallback(static fn () => new QueryBuilder($driverConnection));

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);

        $driverConnection->expects($this->once())->method('beginTransaction');
        $driverConnection
            ->expects($this->once())
            ->method('executeQuery')
            ->with($this->callback(static fn ($sql) => trim($expectedSql) === trim($sql)))
            ->willReturn($result)
        ;
        $driverConnection->expects($this->once())->method('commit');

        $connection = new Connection([], $driverConnection);
        $connection->get();
    }

    public static function providePlatformSql(): iterable
    {
        yield 'MySQL' => [
            new MySQLPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC LIMIT 1 FOR UPDATE',
        ];

        if (class_exists(MySQL80Platform::class)) {
            yield 'MySQL8' => [
                new MySQL80Platform(),
                'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC LIMIT 1 FOR UPDATE SKIP LOCKED',
            ];
        }

        yield 'MariaDB' => [
            new MariaDBPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC LIMIT 1 FOR UPDATE',
        ];

        yield 'MariaDB106' => [
            new MariaDB1060Platform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC LIMIT 1 FOR UPDATE SKIP LOCKED',
        ];

        yield 'Postgres' => [
            new PostgreSQLPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC LIMIT 1 FOR UPDATE SKIP LOCKED',
        ];

        yield 'SQL Server' => [
            new SQLServerPlatform(),
            'SELECT m.* FROM messenger_messages m WITH (UPDLOCK, ROWLOCK, READPAST) WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC OFFSET 0 ROWS FETCH NEXT 1 ROWS ONLY  ',
        ];

        yield 'Oracle' => [
            new OraclePlatform(),
            'SELECT w.id AS "id", w.body AS "body", w.headers AS "headers", w.queue_name AS "queue_name", w.created_at AS "created_at", w.available_at AS "available_at", w.delivered_at AS "delivered_at", w.acknowledged_at AS "acknowledged_at" FROM messenger_messages w WHERE w.id IN (SELECT m.id FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY available_at ASC FETCH NEXT 1 ROWS ONLY) FOR UPDATE SKIP LOCKED',
        ];
    }

    public function testConfigureSchema()
    {
        $driverConnection = $this->getDBALConnection();

        $connection = new Connection(['table_name' => 'queue_table'], $driverConnection);
        $schema = $connection->configureSchema(new Schema(), $driverConnection, static fn () => true);
        $this->assertTrue($schema->hasTable('queue_table'));

        // Ensure the covering index for the SELECT query exists
        $table = $schema->getTable('queue_table');
        $hasCoveringIndex = false;
        foreach ($table->getIndexes() as $index) {
            // Doctrine DBAL 4+: use getIndexedColumns(); fallback to getColumns() for older versions
            $columns = method_exists($index, 'getIndexedColumns')
                ? \array_map(static fn ($ic) => $ic->getColumnName()->toString(), $index->getIndexedColumns())
                : $index->getColumns();

            if ($columns === ['queue_name', 'acknowledged_at', 'available_at', 'delivered_at', 'id']) {
                $hasCoveringIndex = true;
                break;
            }
        }
        $this->assertTrue($hasCoveringIndex, 'Expected covering index on [queue_name, acknowledged_at, available_at, delivered_at, id] not found');
    }

    public function testSetupRestoresSchemaAssetsFilterWhenSchemaUpdateFails()
    {
        $assetFilter = static fn () => true;
        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter($assetFilter);

        $driverConnection = $this->createStub(DBALConnection::class);
        $driverConnection->method('getConfiguration')->willReturn($configuration);
        $exception = new \RuntimeException('Schema update failed.');
        if (method_exists(DBALConnection::class, 'createSchemaManager')) {
            $driverConnection->method('createSchemaManager')->willThrowException($exception);
        } else {
            $driverConnection->method('getSchemaManager')->willThrowException($exception);
        }

        $connection = new Connection([], $driverConnection);

        try {
            $connection->setup();
            $this->fail('An exception should have been thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame($assetFilter, $configuration->getSchemaAssetsFilter());
    }

    public function testConfigureSchemaDifferentDbalConnection()
    {
        $driverConnection = $this->getDBALConnection();
        $driverConnection2 = $this->getDBALConnection();

        $connection = new Connection([], $driverConnection);
        $schema = $connection->configureSchema(new Schema(), $driverConnection2, static fn () => false);
        $this->assertFalse($schema->hasTable('messenger_messages'));
    }

    public function testConfigureSchemaTableExists()
    {
        $driverConnection = $this->getDBALConnection();
        if (method_exists(Schema::class, 'edit')) {
            $schema = (new Schema())->edit()->addTable(new \Doctrine\DBAL\Schema\Table('messenger_messages'))->create();
        } else {
            $schema = new Schema();
            $schema->createTable('messenger_messages');
        }

        $connection = new Connection([], $driverConnection);
        $schema = $connection->configureSchema($schema, $driverConnection, static fn () => true);
        $table = $schema->getTable('messenger_messages');
        $this->assertSame([], $table->getColumns(), 'The table was not overwritten');
    }

    #[DataProvider('provideFindAllSqlGeneratedByPlatform')]
    public function testFindAllSqlGenerated(AbstractPlatform $platform, string $expectedSql)
    {
        $driverConnection = $this->createMock(DBALConnection::class);
        $driverConnection->method('getDatabasePlatform')->willReturn($platform);
        $driverConnection->method('createQueryBuilder')->willReturnCallback(static fn () => new QueryBuilder($driverConnection));

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);

        $driverConnection
            ->expects($this->once())
            ->method('executeQuery')
            ->with($expectedSql)
            ->willReturn($result)
        ;

        $connection = new Connection([], $driverConnection);
        $connection->findAll(50);
    }

    public static function provideFindAllSqlGeneratedByPlatform(): iterable
    {
        yield 'MySQL' => [
            new MySQLPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) LIMIT 50',
        ];

        yield 'MariaDB' => [
            new MariaDBPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) LIMIT 50',
        ];

        yield 'SQL Server' => [
            new SQLServerPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) ORDER BY (SELECT 0) OFFSET 0 ROWS FETCH NEXT 50 ROWS ONLY',
        ];

        yield 'Oracle' => [
            new OraclePlatform(),
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.delivered_at is null OR m.delivered_at < ?) AND (m.available_at <= ?) FETCH NEXT 50 ROWS ONLY',
        ];
    }

    #[DataProvider('provideFindAllInBatchesSqlGeneratedByPlatform')]
    public function testFindAllInBatchesSqlGenerated(AbstractPlatform $platform, string $neverDeliveredSql, string $sameAvailableAtSql, string $nextAvailableAtSql, string $deliveryTimedOutSql, string $sameDeliveredAtSql, string $nextDeliveredAtSql, string $nextTimedOutAvailableAtSql)
    {
        $driverConnection = $this->createStub(DBALConnection::class);
        $driverConnection->method('getDatabasePlatform')->willReturn($platform);
        $driverConnection->method('createQueryBuilder')->willReturnCallback(static fn () => new QueryBuilder($driverConnection));

        $result = $this->createStub(Result::class);
        $neverDelivered = \array_map(static fn (int $id) => ['id' => $id, 'body' => '{}', 'headers' => '[]', 'available_at' => '2019-03-15 12:00:00', 'delivered_at' => null], range(1, 100));
        $deliveryTimedOut = \array_map(static fn (int $id) => ['id' => $id, 'body' => '{}', 'headers' => '[]', 'available_at' => '2019-03-15 12:00:00', 'delivered_at' => '2019-03-15 13:00:00'], range(101, 200));
        $result->method('fetchOne')->willReturn(500);
        $result->method('fetchAllAssociative')->willReturnOnConsecutiveCalls($neverDelivered, [], [], $deliveryTimedOut, [], [], []);

        $statements = [];
        $driverConnection->method('executeQuery')->willReturnCallback(static function (string $sql, array $parameters) use (&$statements, $result) {
            $statements[] = [$sql, $parameters];

            return $result;
        });

        $connection = new Connection([], $driverConnection);

        $this->assertCount(200, iterator_to_array($connection->findAllInBatches(), false));
        $this->assertSame(['SELECT MAX(m.id) FROM messenger_messages m', $neverDeliveredSql, $sameAvailableAtSql, $nextAvailableAtSql, $deliveryTimedOutSql, $sameDeliveredAtSql, $nextDeliveredAtSql, $nextTimedOutAvailableAtSql], array_column($statements, 0));
        $this->assertSame(array_fill(0, 7, 500), array_column(array_column(\array_slice($statements, 1), 1), 2));
        $this->assertSame(['2019-03-15 12:00:00', 100], \array_slice($statements[2][1], 3));
        $this->assertSame(['2019-03-15 12:00:00'], \array_slice($statements[3][1], 3));
        $this->assertSame(['2019-03-15 12:00:00', '2019-03-15 13:00:00', 200], \array_slice($statements[5][1], 4));
        $this->assertSame(['2019-03-15 12:00:00', '2019-03-15 13:00:00'], \array_slice($statements[6][1], 4));
        $this->assertSame(['2019-03-15 12:00:00'], \array_slice($statements[7][1], 4));
    }

    public static function provideFindAllInBatchesSqlGeneratedByPlatform(): iterable
    {
        yield 'MySQL' => [
            new MySQLPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) ORDER BY m.available_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at IS NULL) AND (m.available_at = ?) AND (m.id > ?) ORDER BY m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) AND (m.available_at > ?) ORDER BY m.available_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at = ?) AND (m.id > ?) ORDER BY m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at > ?) ORDER BY m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
        ];

        yield 'MariaDB' => [
            new MariaDBPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) ORDER BY m.available_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at IS NULL) AND (m.available_at = ?) AND (m.id > ?) ORDER BY m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) AND (m.available_at > ?) ORDER BY m.available_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at = ?) AND (m.id > ?) ORDER BY m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at > ?) ORDER BY m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
        ];

        yield 'PostgreSQL' => [
            new PostgreSQLPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at IS NULL) AND (m.available_at = ?) AND (m.id > ?) ORDER BY m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at = ?) AND (m.id > ?) ORDER BY m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at > ?) ORDER BY m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
        ];

        yield 'SQLite' => [
            new SQLitePlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at IS NULL) AND (m.available_at = ?) AND (m.id > ?) ORDER BY m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at = ?) AND (m.id > ?) ORDER BY m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at > ?) ORDER BY m.delivered_at, m.id LIMIT 100',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id LIMIT 100',
        ];

        yield 'SQL Server' => [
            new SQLServerPlatform(),
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) ORDER BY m.available_at, m.delivered_at, m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at IS NULL) AND (m.available_at = ?) AND (m.id > ?) ORDER BY m.delivered_at, m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) ORDER BY m.available_at, m.delivered_at, m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at = ?) AND (m.id > ?) ORDER BY m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at > ?) ORDER BY m.delivered_at, m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
            'SELECT m.* FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id OFFSET 0 ROWS FETCH NEXT 100 ROWS ONLY',
        ];

        yield 'Oracle' => [
            new OraclePlatform(),
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) ORDER BY m.available_at, m.delivered_at, m.id FETCH NEXT 100 ROWS ONLY',
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at IS NULL) AND (m.available_at = ?) AND (m.id > ?) ORDER BY m.delivered_at, m.id FETCH NEXT 100 ROWS ONLY',
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (NOT (m.delivered_at IS NOT NULL)) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id FETCH NEXT 100 ROWS ONLY',
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) ORDER BY m.available_at, m.delivered_at, m.id FETCH NEXT 100 ROWS ONLY',
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at = ?) AND (m.id > ?) ORDER BY m.id FETCH NEXT 100 ROWS ONLY',
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at = ?) AND (m.delivered_at > ?) ORDER BY m.delivered_at, m.id FETCH NEXT 100 ROWS ONLY',
            'SELECT m.id AS "id", m.body AS "body", m.headers AS "headers", m.queue_name AS "queue_name", m.created_at AS "created_at", m.available_at AS "available_at", m.delivered_at AS "delivered_at", m.acknowledged_at AS "acknowledged_at" FROM messenger_messages m WHERE (m.queue_name = ?) AND (m.acknowledged_at is null) AND (m.available_at <= ?) AND (m.id <= ?) AND (m.delivered_at < ?) AND (m.available_at > ?) ORDER BY m.available_at, m.delivered_at, m.id FETCH NEXT 100 ROWS ONLY',
        ];
    }

    public function testConfigureSchemaOracleSequenceNameSuffixed()
    {
        $driverConnection = $this->createStub(DBALConnection::class);
        $driverConnection->method('getDatabasePlatform')->willReturn(new OraclePlatform());

        // Mock the result returned by executeQuery to be an Oracle version 12.1.0 or higher.
        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn('12.1.0');
        $driverConnection->method('executeQuery')->willReturn($result);

        $connection = new Connection(['table_name' => 'messenger_messages'], $driverConnection);
        $schema = $connection->configureSchema(new Schema(), $driverConnection, static fn () => true);

        $expectedSuffix = '_seq';
        $sequences = $schema->getSequences();
        $this->assertCount(1, $sequences);
        $sequence = array_pop($sequences);
        if ($sequence instanceof NamedObject) {
            // DBAL 4.4+
            $sequenceName = $sequence->getObjectName()->toString();
        } else {
            // DBAL < 4.4
            $sequenceName = $sequence->getName();
        }
        $sequenceNameSuffix = substr($sequenceName, -\strlen($expectedSuffix));
        $this->assertSame($expectedSuffix, $sequenceNameSuffix);
    }
}
