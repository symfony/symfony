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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PDODriverException;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceiver;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\PostgreSqlConnection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class PostgreSqlConnectionTest extends TestCase
{
    public function testSerialize()
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot serialize '.PostgreSqlConnection::class);

        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $connection = new PostgreSqlConnection([], $driverConnection);
        serialize($connection);
    }

    public function testUnserialize()
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot unserialize '.PostgreSqlConnection::class);

        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $connection = new PostgreSqlConnection([], $driverConnection);
        $connection->__unserialize([]);
    }

    public function testBuildConfigurationWithInvalidQueryOptions()
    {
        $cases = [
            'check_delayed_interval=1m' => 'Option "check_delayed_interval" of the Doctrine Messenger transport must be an integer.',
            'get_notify_timeout=abc' => 'Option "get_notify_timeout" of the Doctrine Messenger transport must be an integer.',
        ];

        foreach ($cases as $query => $message) {
            try {
                PostgreSqlConnection::buildConfiguration('doctrine://default?'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testListenOnConnection()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $this->assertFalse($connection->isListening());

        $connection->listen();

        $this->assertTrue($connection->isListening());

        $connection->__destruct();

        $this->assertFalse($connection->isListening());
    }

    public function testListenIsForgottenWhenTheConnectionIsLost()
    {
        $driverConnection = $this->createMock(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('executeQuery')->willThrowException(new ConnectionException(PDODriverException::new(new \PDOException('server closed the connection unexpectedly')), null));
        $driverConnection->expects($this->once())->method('close');

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);
        $connection->listen();

        $this->assertTrue($connection->closeIfDisconnected());
        $this->assertFalse($connection->isListening());

        $driverConnection->expects($this->never())->method('executeStatement');
        $connection->__destruct();
    }

    public function testWaitForNotifyCallsListenAndGetNotify()
    {
        $driverConnection = $this->createMock(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $wrappedConnection = new class {
            public array $notifyTimeouts = [];

            public function getNotify(int $fetchMode = \PDO::FETCH_ASSOC, int|float $timeoutMs = 0)
            {
                $this->notifyTimeouts[] = $timeoutMs;

                return false;
            }
        };

        $driverConnection
            ->expects(self::once())
            ->method('getNativeConnection')
            ->willReturn($wrappedConnection);

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $result = $connection->waitForNotify(60000);

        $this->assertFalse($result);
        $this->assertTrue($connection->isListening());
        $this->assertSame([60000], $wrappedConnection->notifyTimeouts);
    }

    public function testWaitForNotifyDrainsTheNotificationsThatQueuedUp()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $wrappedConnection = new class {
            public array $notifyTimeouts = [];
            public int $pending = 3;

            public function getNotify(int $fetchMode = \PDO::FETCH_ASSOC, int|float $timeoutMs = 0)
            {
                $this->notifyTimeouts[] = $timeoutMs;

                if (0 === $this->pending) {
                    return false;
                }

                --$this->pending;

                return ['message' => 'queue_table', 'pid' => 42, 'payload' => 'default'];
            }
        };

        $driverConnection
            ->method('getNativeConnection')
            ->willReturn($wrappedConnection);

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $this->assertTrue($connection->waitForNotify(60000));
        $this->assertSame([60000, 0, 0, 0], $wrappedConnection->notifyTimeouts);
        $this->assertSame(0, $wrappedConnection->pending);

        $this->assertFalse($connection->waitForNotify(60000));
        $this->assertSame([60000, 0, 0, 0, 60000], $wrappedConnection->notifyTimeouts);
    }

    public function testWaitForNotifyIgnoresTheNotificationsOfOtherQueues()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $wrappedConnection = new class {
            public array $notifyTimeouts = [];
            public array $notifications = [];

            public function getNotify(int $fetchMode = \PDO::FETCH_ASSOC, int|float $timeoutMs = 0)
            {
                $this->notifyTimeouts[] = $timeoutMs;

                return array_shift($this->notifications) ?? false;
            }
        };

        $driverConnection
            ->method('getNativeConnection')
            ->willReturn($wrappedConnection);

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table', 'queue_name' => 'high'], $driverConnection);

        $wrappedConnection->notifications = [
            ['message' => 'queue_table', 'pid' => 42, 'payload' => 'low'],
            ['message' => 'other_channel', 'pid' => 42, 'payload' => 'high'],
        ];
        $this->assertFalse($connection->waitForNotify(60000));
        $this->assertSame([60000, 0, 0], $wrappedConnection->notifyTimeouts);

        $wrappedConnection->notifications = [
            ['message' => 'queue_table', 'pid' => 42, 'payload' => 'low'],
            ['message' => 'queue_table', 'pid' => 42, 'payload' => 'high'],
        ];
        $this->assertTrue($connection->waitForNotify(60000));
        $this->assertSame([], $wrappedConnection->notifications);

        $wrappedConnection->notifications = [['message' => 'queue_table', 'pid' => 42, 'payload' => 'low']];
        $this->assertTrue($connection->waitForNotify(60000, ['high', 'low']));
    }

    public function testGetCollectsNotificationsWithoutWaitingWhenNoExternalListenerIsActive()
    {
        [$connection, $wrappedConnection] = $this->createConnectionWithNotifyTimeoutCapture([
            'table_name' => 'queue_table',
        ]);

        // first get(): queueEmptiedAt === null -> parent::get(), sets queueEmptiedAt
        $connection->get();
        // second/third get(): queueEmptiedAt !== null -> collects pending notifications
        $connection->get();
        $connection->get();

        $this->assertTrue($connection->isListening());
        $this->assertSame([0, 0], $wrappedConnection->notifyTimeouts);
    }

    public function testGetDoesNotWaitForNotifyWhenTimeoutIsSetToZero()
    {
        [$connection, $wrappedConnection] = $this->createConnectionWithNotifyTimeoutCapture([
            'table_name' => 'queue_table',
            'get_notify_timeout' => 0,
        ]);

        $connection->get();
        $connection->get();

        $this->assertSame([0], $wrappedConnection->notifyTimeouts);
    }

    public function testWorkerKeepsPollingItsOtherReceiversWhileThePostgreSqlQueueIsEmpty()
    {
        $clock = new MockClock();
        $startedAt = $clock->now()->getTimestamp();

        // a blocking getNotify() would move the clock forward
        [$connection] = $this->createConnectionWithNotifyTimeoutCapture(['table_name' => 'queue_table'], $clock);

        $otherReceiver = new class implements ReceiverInterface {
            public int $calls = 0;

            public function get(): iterable
            {
                ++$this->calls;

                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };

        $worker = new Worker([
            'pgsql' => new DoctrineReceiver($connection),
            'other' => $otherReceiver,
        ], $this->createStub(MessageBusInterface::class), clock: $clock);

        $worker->run(['sleep' => 1000000, 'time_limit' => 5]);

        $this->assertSame(5, $otherReceiver->calls);
        $this->assertSame(5, $clock->now()->getTimestamp() - $startedAt);
    }

    private function createConnectionWithNotifyTimeoutCapture(array $configuration, ?MockClock $clock = null): array
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $driverConnection
            ->method('getDatabasePlatform')
            ->willReturn(new PostgreSQLPlatform());

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn(new QueryBuilder($driverConnection));

        $wrappedConnection = new class($clock) {
            public array $notifyTimeouts = [];

            public function __construct(private ?MockClock $clock)
            {
            }

            public function getNotify(int $fetchMode = \PDO::FETCH_ASSOC, int|float $timeoutMs = 0)
            {
                $this->notifyTimeouts[] = $timeoutMs;
                $this->clock?->sleep($timeoutMs / 1000);

                return false;
            }
        };

        $driverConnection
            ->method('getNativeConnection')
            ->willReturn($wrappedConnection);

        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')
            ->willReturn(false);
        $driverConnection
            ->method('executeQuery')
            ->willReturn(new Result($driverResult, $driverConnection));

        return [new PostgreSqlConnection($configuration, $driverConnection), $wrappedConnection];
    }

    public function testGetSkipsBlockingWhenListenCalledExternally()
    {
        $driverConnection = $this->createMock(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $driverConnection
            ->method('getDatabasePlatform')
            ->willReturn(new PostgreSQLPlatform());

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn(new QueryBuilder($driverConnection));

        // getNativeConnection should never be called since blocking is skipped
        $driverConnection
            ->expects(self::never())
            ->method('getNativeConnection');

        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')
            ->willReturn(false);
        $driverConnection
            ->method('executeQuery')
            ->willReturn(new Result($driverResult, $driverConnection));

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        // External listener calls listen()
        $connection->listen();

        // get() should always delegate to parent without blocking
        $connection->get();
        $connection->get();
        $connection->get();
    }

    public function testNotificationsAreSharedWithTheOtherTransportsOfTheConnection()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('createQueryBuilder')->willReturnCallback(static fn () => new QueryBuilder($driverConnection));

        $nativeConnection = new class {
            public array $notifications = [];

            public function pgsqlGetNotify()
            {
                return array_shift($this->notifications) ?? false;
            }

            public function getNotify()
            {
                return array_shift($this->notifications) ?? false;
            }
        };
        $driverConnection->method('getNativeConnection')->willReturn($nativeConnection);

        $queries = [];
        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')->willReturn(false);
        $driverConnection->method('executeQuery')->willReturnCallback(static function (string $sql, array $params) use (&$queries, $driverResult, $driverConnection) {
            $queries[] = $params[0];

            return new Result($driverResult, $driverConnection);
        });

        $high = new PostgreSqlConnection(['table_name' => 'queue_table', 'queue_name' => 'high'], $driverConnection);
        $low = new PostgreSqlConnection(['table_name' => 'queue_table', 'queue_name' => 'low'], $driverConnection);
        $other = new PostgreSqlConnection(['table_name' => 'other_table', 'queue_name' => 'low'], $driverConnection);

        foreach ([1, 2] as $i) {
            $high->get();
            $low->get();
            $other->get();
        }

        $queries = [];
        $nativeConnection->notifications = [
            ['message' => 'queue_table', 'payload' => 'low'],
            ['message' => 'queue_table', 'payload' => 'low'],
            ['message' => 'other_table', 'payload' => 'low'],
        ];
        $high->get();
        $this->assertSame([], $queries);
        $low->get();
        $this->assertSame(['low'], $queries);
        $low->get();
        $this->assertSame(['low'], $queries);
        $other->get();
        $this->assertSame(['low', 'low'], $queries);

        $queries = [];
        $nativeConnection->notifications = [
            ['message' => 'channel_of_the_app'],
            ['message' => 'queue_table', 'payload' => 'low'],
            ['message' => 'queue_table', 'payload' => 'high'],
        ];
        $high->get();
        $low->get();
        $this->assertSame(['high', 'low'], $queries);
    }

    public function testQueueIsCheckedAgainAfterAReconnection()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('createQueryBuilder')->willReturnCallback(static fn () => new QueryBuilder($driverConnection));

        $nativeConnection = new class {
            public function pgsqlGetNotify()
            {
                return false;
            }

            public function getNotify()
            {
                return false;
            }
        };
        $driverConnection->method('getNativeConnection')->willReturnCallback(static function () use (&$nativeConnection) { return $nativeConnection; });

        $queries = 0;
        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')->willReturn(false);
        $driverConnection->method('executeQuery')->willReturnCallback(static function () use (&$queries, $driverResult, $driverConnection) {
            ++$queries;

            return new Result($driverResult, $driverConnection);
        });

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);
        $connection->get();
        $connection->get();
        $connection->get();
        $this->assertSame(2, $queries);

        $nativeConnection = clone $nativeConnection;
        $connection->get();
        $connection->get();
        $this->assertSame(3, $queries);
    }

    public function testDestructDoesNotThrowWhenTheConnectionIsLost()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('isConnected')->willReturn(true);
        $driverConnection->method('executeStatement')->willReturnCallback(function (string $sql) {
            if (str_starts_with($sql, 'UNLISTEN')) {
                throw $this->createStub(DBALException::class);
            }

            return 0;
        });

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);
        $connection->listen();
        $connection->__destruct();

        $this->assertFalse($connection->isListening());
    }

    public function testResetDoesNotReconnectToUnlistenWhenTheConnectionIsClosed()
    {
        $statements = [];
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('isConnected')->willReturn(false);
        $driverConnection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements) {
            $statements[] = $sql;

            return 0;
        });

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);
        $connection->listen();
        $connection->reset();

        $this->assertFalse($connection->isListening());
        $this->assertSame(['LISTEN "queue_table"'], $statements);
    }

    public function testIsListeningReturnsFalseWhenGetHasNotBeenCalled()
    {
        $driverConnection = $this->createStub(Connection::class);
        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $this->assertFalse($connection->isListening());
    }

    public function testListenWithoutDatabaseRegistration()
    {
        $driverConnection = $this->createMock(Connection::class);
        // executeStatement should NOT be called when registerOnDatabase is false
        $driverConnection->expects(self::never())->method('executeStatement');

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $connection->listen(registerOnDatabase: false);

        // notifyHandledExternally should still be set (get() skips blocking)
        $this->assertFalse($connection->isListening());
    }

    public function testListenWithDatabaseRegistrationIsDefault()
    {
        $driverConnection = $this->createMock(Connection::class);
        $driverConnection->method('isConnected')->willReturn(true);
        // executeStatement will be called for LISTEN and then UNLISTEN in __destruct
        $driverConnection->expects(self::exactly(2))->method('executeStatement')
            ->willReturn(1);

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $connection->listen();

        $this->assertTrue($connection->isListening());
    }

    public function testGetSkipsBlockingWhenListenCalledWithoutDatabaseRegistration()
    {
        $driverConnection = $this->createMock(Connection::class);

        $driverConnection
            ->method('getDatabasePlatform')
            ->willReturn(new PostgreSQLPlatform());

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn(new QueryBuilder($driverConnection));

        // getNativeConnection should never be called since blocking is skipped
        $driverConnection
            ->expects(self::never())
            ->method('getNativeConnection');

        // Allow executeStatement for the base get() flow, but not for LISTEN
        $driverConnection->method('executeStatement')->willReturn(1);

        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')
            ->willReturn(false);
        $driverConnection
            ->method('executeQuery')
            ->willReturn(new Result($driverResult, $driverConnection));

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        // External listener calls listen() without database registration
        $connection->listen(registerOnDatabase: false);

        // get() should always delegate to parent without blocking
        $connection->get();
        $connection->get();
    }
}
