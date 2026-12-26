<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Tests\EventListener;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PDODriverException;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Type;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Doctrine\EventListener\PostgreSqlNotifyOnIdleListener;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\PostgreSqlConnection;
use Symfony\Component\Messenger\Cooldown\CooldownStatus;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerTransportCoolingDownEvent;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Messenger\WorkerMetadata;

class PostgreSqlNotifyOnIdleListenerTest extends TestCase
{
    private function createPostgreSqlConnection(array $additionalConfig = []): PostgreSqlConnection
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        return new PostgreSqlConnection($additionalConfig + ['table_name' => 'queue_table'], $driverConnection);
    }

    private function createWorkerWithTransports(array $transportNames): Worker
    {
        $worker = $this->createStub(Worker::class);
        $worker->method('getMetadata')->willReturn(new WorkerMetadata(['transportNames' => $transportNames]));

        return $worker;
    }

    public function testListenIsCalledOnWorkerStarted()
    {
        $connection = $this->createPostgreSqlConnection();

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $this->assertFalse($connection->isListening());

        $listener->onWorkerStarted(new WorkerStartedEvent($this->createWorkerWithTransports(['async'])));

        $this->assertTrue($connection->isListening());
    }

    public function testListenIsNotCalledForUnknownTransport()
    {
        $connection = $this->createPostgreSqlConnection();

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $listener->onWorkerStarted(new WorkerStartedEvent($this->createWorkerWithTransports(['other'])));

        $this->assertFalse($connection->isListening());
    }

    public function testNoWaitWhenWorkerIsNotIdle()
    {
        $connection = $this->createPostgreSqlConnection();

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));

        // isIdle=false, should not try to wait
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, false));

        $this->assertTrue(true);
    }

    public function testNoWaitWhenNoPostgreSqlConnection()
    {
        $listener = new PostgreSqlNotifyOnIdleListener();
        $worker = $this->createWorkerWithTransports(['other']);

        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertTrue(true);
    }

    public function testNoWaitWhenTimeoutsAreZero()
    {
        $connection = $this->createPostgreSqlConnection([
            'get_notify_timeout' => 0,
            'check_delayed_interval' => 0,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));

        // Both timeouts are 0: should return immediately without blocking
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertTrue(true);
    }

    public function testMultipleTransportsOnlyFirstGetsDbListen()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $conn1 = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);
        $conn2 = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('high', $conn1);
        $listener->addConnection('low', $conn2);

        $listener->onWorkerStarted(new WorkerStartedEvent($this->createWorkerWithTransports(['high', 'low'])));

        // Only the active (first) connection should have LISTEN registered on DB
        $this->assertTrue($conn1->isListening());
        // The second connection should NOT have LISTEN registered on DB
        $this->assertFalse($conn2->isListening());
    }

    public function testMismatchedTableNamesThrows()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $conn1 = new PostgreSqlConnection(['table_name' => 'table_a'], $driverConnection);
        $conn2 = new PostgreSqlConnection(['table_name' => 'table_b'], $driverConnection);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('high', $conn1);
        $listener->addConnection('low', $conn2);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('table_name');

        $listener->onWorkerStarted(new WorkerStartedEvent($this->createWorkerWithTransports(['high', 'low'])));
    }

    public function testMismatchedDriverConnectionsThrows()
    {
        $driverConnection1 = $this->createStub(Connection::class);
        $driverConnection1->method('executeStatement')->willReturn(1);
        $driverConnection2 = $this->createStub(Connection::class);
        $driverConnection2->method('executeStatement')->willReturn(1);

        $conn1 = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection1);
        $conn2 = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection2);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('high', $conn1);
        $listener->addConnection('low', $conn2);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('DBAL connection');

        $listener->onWorkerStarted(new WorkerStartedEvent($this->createWorkerWithTransports(['high', 'low'])));
    }

    public function testSingleTransportDoesNotThrowValidation()
    {
        $connection = $this->createPostgreSqlConnection();

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $listener->onWorkerStarted(new WorkerStartedEvent($this->createWorkerWithTransports(['async'])));

        $this->assertTrue($connection->isListening());
    }

    public function testGetSubscribedEvents()
    {
        $this->assertSame([
            WorkerStartedEvent::class => 'onWorkerStarted',
            WorkerMessageReceivedEvent::class => ['onMessageReceived', -1024],
            WorkerMessageHandledEvent::class => 'onMessageSettled',
            WorkerMessageFailedEvent::class => 'onMessageSettled',
            WorkerRunningEvent::class => ['onWorkerRunning', 1024],
            WorkerTransportCoolingDownEvent::class => 'onTransportCoolingDown',
        ], PostgreSqlNotifyOnIdleListener::getSubscribedEvents());
    }

    private function createConnectionWithGetNotifyCapture(array $config, ?string $delayedAvailableAt = null, array $notifications = []): array
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('createQueryBuilder')->willReturn(new QueryBuilder($driverConnection));

        // For getEarliestDelayedMessageTime(), applies "available_at > ?" to the values sent to the database
        $driverConnection->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $params, array $types) use ($driverConnection, $delayedAvailableAt) {
                $type = method_exists(Configuration::class, 'getTypeProvider') ? (new Configuration())->getTypeProvider()->get($types[1]) : Type::getType($types[1]);
                $now = $type->convertToDatabaseValue($params[1], new PostgreSQLPlatform());
                $delayedResult = $this->createStub(DriverResult::class);
                $delayedResult->method('fetchOne')->willReturn(null !== $delayedAvailableAt && $delayedAvailableAt > $now ? $delayedAvailableAt : false);

                return new Result($delayedResult, $driverConnection);
            });

        // Use ArrayObject so object identity survives array destructuring
        // (plain array references are lost when using [$a, $b] = ...)
        $capturedTimeouts = new \ArrayObject();
        $wrappedConnection = new class($capturedTimeouts, $notifications) {
            public function __construct(
                private \ArrayObject $captured,
                private array $notifications,
            ) {
            }

            public function getNotify(int $fetchMode, int $timeout): array|false
            {
                $this->captured[] = $timeout;

                return array_shift($this->notifications) ?? false;
            }
        };

        $driverConnection->method('getNativeConnection')->willReturn($wrappedConnection);

        $connection = new PostgreSqlConnection($config + ['table_name' => 'queue_table', 'queue_name' => 'default'], $driverConnection);

        return [$connection, $capturedTimeouts, $driverConnection];
    }

    public function testTheWorkerSleepsWhenNoNotificationArrivesBeforeTheTimeout()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning($event = new WorkerRunningEvent($worker, true));

        $this->assertCount(1, $capturedTimeouts);
        $this->assertFalse($event->shouldSkipSleep());
    }

    public function testNoWaitWhileMessagesAreNotSettled()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($listener);

        $worker = $this->createWorkerWithTransports(['async']);
        $envelope = new Envelope(new \stdClass());
        $dispatcher->dispatch(new WorkerStartedEvent($worker));
        $dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, 'async'));
        $dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, 'async'));

        $dispatcher->dispatch($event = new WorkerRunningEvent($worker, true));
        $this->assertCount(0, $capturedTimeouts);
        $this->assertFalse($event->shouldSkipSleep());

        $dispatcher->dispatch(new WorkerMessageHandledEvent($envelope, 'async'));
        $dispatcher->dispatch(new WorkerRunningEvent($worker, true));
        $this->assertCount(0, $capturedTimeouts);

        $dispatcher->dispatch(new WorkerMessageFailedEvent($envelope, 'async', new \Exception()));
        $dispatcher->dispatch(new WorkerRunningEvent($worker, true));
        $this->assertCount(1, $capturedTimeouts);
    }

    public function testSkippedMessagesDoNotPreventWaiting()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($listener);
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static fn (WorkerMessageReceivedEvent $event) => $event->shouldHandle(false));

        $worker = $this->createWorkerWithTransports(['async']);
        $dispatcher->dispatch(new WorkerStartedEvent($worker));
        $dispatcher->dispatch(new WorkerMessageReceivedEvent(new Envelope(new \stdClass()), 'async'));
        $dispatcher->dispatch(new WorkerRunningEvent($worker, true));

        $this->assertCount(1, $capturedTimeouts);
    }

    public function testTheWorkerPollsAgainRightAwayWhenANotificationArrives()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ], null, [['message' => 'queue_table', 'pid' => 42, 'payload' => 'default']]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning($event = new WorkerRunningEvent($worker, true));

        $this->assertSame([60000, 0], $capturedTimeouts->getArrayCopy());
        $this->assertTrue($event->shouldSkipSleep());
    }

    public function testTheWorkerCanBeStoppedAfterTheWait()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ], null, [['message' => 'queue_table', 'pid' => 42, 'payload' => 'default']]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $waits = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function () use ($capturedTimeouts, &$waits) {
            $waits = $capturedTimeouts->getArrayCopy();
        });
        $dispatcher->addSubscriber($listener);

        $worker = $this->createWorkerWithTransports(['async']);
        $dispatcher->dispatch(new WorkerStartedEvent($worker));
        $dispatcher->dispatch(new WorkerRunningEvent($worker, true));

        $this->assertSame([60000, 0], $waits);
    }

    public function testTheWorkerSleepsWhenTheNotificationIsForAnotherQueue()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ], null, [['message' => 'queue_table', 'pid' => 42, 'payload' => 'other']]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning($event = new WorkerRunningEvent($worker, true));

        $this->assertSame([60000, 0], $capturedTimeouts->getArrayCopy());
        $this->assertFalse($event->shouldSkipSleep());
    }

    public function testTheWorkerPollsAgainRightAwayWhenANotificationArrivesForAnyOfItsQueues()
    {
        [$high, , $driverConnection] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
            'queue_name' => 'high',
        ], null, [['message' => 'queue_table', 'pid' => 42, 'payload' => 'low']]);
        $low = new PostgreSqlConnection(['table_name' => 'queue_table', 'queue_name' => 'low', 'get_notify_timeout' => 60000], $driverConnection);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('high', $high);
        $listener->addConnection('low', $low);

        $worker = $this->createWorkerWithTransports(['high', 'low']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning($event = new WorkerRunningEvent($worker, true));

        $this->assertTrue($event->shouldSkipSleep());
    }

    public function testABacklogOfNotificationsCostsASinglePoll()
    {
        $notification = ['message' => 'queue_table', 'pid' => 42, 'payload' => 'default'];
        // one NOTIFY per message inserted while the worker was busy handling other messages
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ], null, [$notification, $notification, $notification]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning($event = new WorkerRunningEvent($worker, true));

        $this->assertSame([60000, 0, 0, 0], $capturedTimeouts->getArrayCopy());
        $this->assertTrue($event->shouldSkipSleep());

        $listener->onWorkerRunning($event = new WorkerRunningEvent($worker, true));

        $this->assertSame([60000, 0, 0, 0, 60000], $capturedTimeouts->getArrayCopy());
        $this->assertFalse($event->shouldSkipSleep());
    }

    public function testTimeoutCappedByDeadline()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker, microtime(true) + 2));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertCount(1, $capturedTimeouts);
        $this->assertGreaterThan(0, $capturedTimeouts[0]);
        $this->assertLessThanOrEqual(2500, $capturedTimeouts[0]);
    }

    public function testTimeoutCappedByDelayedMessage()
    {
        $future = new \DateTimeImmutable('+3 seconds', new \DateTimeZone('UTC'));

        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture(
            ['get_notify_timeout' => 60000],
            $future->format('Y-m-d H:i:s.u'),
        );

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertCount(1, $capturedTimeouts);
        $this->assertGreaterThan(0, $capturedTimeouts[0]);
        $this->assertLessThanOrEqual(4000, $capturedTimeouts[0]);
    }

    public function testTimeoutCappedByDelayedMessageWhenTheClockIsNotInUtc()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture(
            ['get_notify_timeout' => 60000],
            '2024-05-02 10:00:30',
        );

        $listener = new PostgreSqlNotifyOnIdleListener(null, new MockClock('2024-05-02 12:00:00', 'Europe/Paris'));
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertSame([30000], $capturedTimeouts->getArrayCopy());
    }

    public function testTimeoutCappedByCooldown()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $clock = new MockClock('2026-12-24 10:00:00 UTC');
        $listener = new PostgreSqlNotifyOnIdleListener(null, $clock);
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onTransportCoolingDown(new WorkerTransportCoolingDownEvent('async', CooldownStatus::until($clock->now()->modify('+3 seconds'))));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));
        $this->assertSame([3000], $capturedTimeouts->getArrayCopy());

        // the worker polls the transport before the next wait
        $clock->sleep(3);
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));
        $this->assertSame([3000], $capturedTimeouts->getArrayCopy());

        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));
        $this->assertSame([3000, 60000], $capturedTimeouts->getArrayCopy());
    }

    public function testNoWaitWhenTheEndOfACooldownIsNotKnown()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onTransportCoolingDown(new WorkerTransportCoolingDownEvent('async', CooldownStatus::indefinite()));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertCount(0, $capturedTimeouts);

        $envelope = new Envelope(new \stdClass());
        $listener->onMessageReceived(new WorkerMessageReceivedEvent($envelope, 'async'));
        $listener->onMessageSettled();
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));
        $this->assertSame([60000], $capturedTimeouts->getArrayCopy());
    }

    public function testTimeoutUsesMinOfAllConstraints()
    {
        // Delayed message in 10 seconds, deadline in 5 seconds, config 60s
        $future = new \DateTimeImmutable('+10 seconds', new \DateTimeZone('UTC'));

        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture(
            ['get_notify_timeout' => 60000],
            $future->format('Y-m-d H:i:s.u'),
        );

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker, microtime(true) + 5));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        // Should pick deadline (5s) as minimum over delayed (10s) and config (60s)
        $this->assertCount(1, $capturedTimeouts);
        $this->assertGreaterThan(0, $capturedTimeouts[0]);
        $this->assertLessThanOrEqual(5500, $capturedTimeouts[0]);
    }

    public function testNoWaitWhenDeadlineAlreadyPassed()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', $connection);

        $worker = $this->createWorkerWithTransports(['async']);
        // Use a deadline already in the past
        $listener->onWorkerStarted(new WorkerStartedEvent($worker, microtime(true) - 1));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        // Should not call waitForNotify when deadline has passed
        $this->assertCount(0, $capturedTimeouts);
    }

    public function testTimeoutCappedBySleepWhenNonPgTransportsPresent()
    {
        [$connection, $capturedTimeouts] = $this->createConnectionWithGetNotifyCapture([
            'get_notify_timeout' => 60000,
        ]);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('pg_transport', $connection);

        // Worker consumes from both a PG and a non-PG transport
        $worker = $this->createWorkerWithTransports(['pg_transport', 'redis_transport']);
        // sleep = 2_000_000 microseconds = 2s → cap should be 2000ms
        $listener->onWorkerStarted(new WorkerStartedEvent($worker, null, 2000000));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertCount(1, $capturedTimeouts);
        $this->assertLessThanOrEqual(2000, $capturedTimeouts[0]);
        $this->assertGreaterThan(0, $capturedTimeouts[0]);
    }

    public function testTimeoutNotCappedBySleepWhenAllTransportsArePg()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('createQueryBuilder')->willReturn(new QueryBuilder($driverConnection));

        $delayedResult = $this->createStub(DriverResult::class);
        $delayedResult->method('fetchOne')->willReturn(false);
        $driverConnection->method('executeQuery')
            ->willReturn(new Result($delayedResult, $driverConnection));

        $capturedTimeouts = new \ArrayObject();
        $wrappedConnection = new class($capturedTimeouts) {
            public function __construct(private \ArrayObject $captured)
            {
            }

            public function getNotify(int $fetchMode, int $timeout): false
            {
                $this->captured[] = $timeout;

                return false;
            }
        };
        $driverConnection->method('getNativeConnection')->willReturn($wrappedConnection);

        $conn1 = new PostgreSqlConnection(['table_name' => 'queue_table', 'queue_name' => 'default', 'get_notify_timeout' => 60000], $driverConnection);
        $conn2 = new PostgreSqlConnection(['table_name' => 'queue_table', 'queue_name' => 'other', 'get_notify_timeout' => 60000], $driverConnection);

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('high', $conn1);
        $listener->addConnection('low', $conn2);

        // All transports are PG, idleTimeout = 1s → should NOT cap to 1000ms
        $worker = $this->createWorkerWithTransports(['high', 'low']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker, null, 1000000));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));

        $this->assertCount(1, $capturedTimeouts);
        // Without sleep cap, the full 60000ms config timeout should be used
        $this->assertSame(60000, $capturedTimeouts[0]);
    }

    public function testNoWaitWhenTheDatabaseIsUnreachable()
    {
        $driverConnection = $this->createMock(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('executeQuery')->willThrowException(new ConnectionException(PDODriverException::new(new \PDOException('SQLSTATE[08006] [7] connection to server failed: Connection refused')), null));
        $driverConnection->expects($this->once())->method('close');
        $driverConnection->expects($this->never())->method('getNativeConnection');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $listener = new PostgreSqlNotifyOnIdleListener($logger);
        $listener->addConnection('async', new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection));

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));
    }

    public function testTheLostConnectionIsLoggedOncePerOutage()
    {
        $down = true;
        $result = $this->createStub(DriverResult::class);
        $result->method('fetchOne')->willReturn(false);
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('executeQuery')->willReturnCallback(static function () use (&$down, $result, $driverConnection) {
            if ($down) {
                throw new ConnectionException(PDODriverException::new(new \PDOException('SQLSTATE[08006] [7] connection to server failed: Connection refused')), null);
            }

            return new Result($result, $driverConnection);
        });
        $driverConnection->method('getNativeConnection')->willReturn(new class {
            public function getNotify(int $fetchMode, int $timeout): false
            {
                return false;
            }
        });

        $logger = new class extends AbstractLogger {
            public array $levels = [];

            public function log($level, $message, array $context = []): void
            {
                if ('debug' !== $level) {
                    $this->levels[] = $level;
                }
            }
        };

        $listener = new PostgreSqlNotifyOnIdleListener($logger);
        $listener->addConnection('async', new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection));

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));

        $idle = new WorkerRunningEvent($worker, true);
        $listener->onWorkerRunning($idle);
        $listener->onWorkerRunning($idle);
        $listener->onWorkerRunning($idle);
        $down = false;
        $listener->onWorkerRunning($idle);
        $listener->onWorkerRunning($idle);
        $down = true;
        $listener->onWorkerRunning($idle);
        $listener->onWorkerRunning($idle);

        $this->assertSame(['warning', 'info', 'warning'], $logger->levels);
    }

    public function testErrorsOtherThanALostConnectionAreThrown()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('executeQuery')->willReturnCallback(function (string $sql) use ($driverConnection) {
            if ('SELECT 1' !== $sql) {
                throw new DriverException(PDODriverException::new(new \PDOException('SQLSTATE[42703]: Undefined column: 7 ERROR:  column "available_at" does not exist')), null);
            }

            return new Result($this->createStub(DriverResult::class), $driverConnection);
        });

        $listener = new PostgreSqlNotifyOnIdleListener();
        $listener->addConnection('async', new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection));

        $worker = $this->createWorkerWithTransports(['async']);
        $listener->onWorkerStarted(new WorkerStartedEvent($worker));

        $this->expectException(DriverException::class);
        $listener->onWorkerRunning(new WorkerRunningEvent($worker, true));
    }
}
