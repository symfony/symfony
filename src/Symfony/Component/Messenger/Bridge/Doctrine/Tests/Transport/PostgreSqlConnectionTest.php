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
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\Table;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\PostgreSqlConnection;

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
        $driverConnection = $this->createMock(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);

        $driverConnection
            ->method('getDatabasePlatform')
            ->willReturn(new PostgreSQLPlatform());

        $driverConnection
            ->method('createQueryBuilder')
            ->willReturn(new QueryBuilder($driverConnection));

        $wrappedConnection = new class {
            private int $notifyCalls = 0;

            public function pgsqlGetNotify()
            {
                ++$this->notifyCalls;

                return false;
            }

            public function getNotify()
            {
                ++$this->notifyCalls;

                return false;
            }

            public function countNotifyCalls()
            {
                return $this->notifyCalls;
            }
        };

        $driverConnection
            ->expects(self::exactly(2))
            ->method('getNativeConnection')
            ->willReturn($wrappedConnection);

        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')
            ->willReturn(false);
        $driverConnection
            ->method('executeQuery')
            ->willReturn(new Result($driverResult, $driverConnection));

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $connection->get(); // first time we have queueEmptiedAt === null, fallback on the parent implementation
        $connection->get();
        $connection->get();

        $this->assertTrue($connection->isListening());

        $this->assertSame(2, $wrappedConnection->countNotifyCalls());

        $connection->__destruct();

        $this->assertFalse($connection->isListening());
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

        $connection = $this->createListeningConnection($driverConnection);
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

        $connection = $this->createListeningConnection($driverConnection);
        $connection->reset();

        $this->assertFalse($connection->isListening());
        $this->assertSame(['LISTEN "queue_table"'], $statements);
    }

    public function testGetExtraSetupSqlWrongTable()
    {
        $driverConnection = $this->createStub(Connection::class);
        $driverConnection->method('executeStatement')->willReturn(1);
        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $table = new Table('queue_table');
        // don't set the _symfony_messenger_table_name option
        $this->assertSame([], $connection->getExtraSetupSqlForTable($table));
    }

    public function testIsListeningReturnsFalseWhenGetHasNotBeenCalled()
    {
        $driverConnection = $this->createStub(Connection::class);
        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);

        $this->assertFalse($connection->isListening());
    }

    private function createListeningConnection(Connection&Stub $driverConnection): PostgreSqlConnection
    {
        $driverConnection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $driverConnection->method('createQueryBuilder')->willReturn(new QueryBuilder($driverConnection));

        $wrappedConnection = new class {
            public function pgsqlGetNotify()
            {
                return false;
            }

            public function getNotify()
            {
                return false;
            }
        };

        $driverConnection->method('getNativeConnection')->willReturn($wrappedConnection);
        $driverResult = $this->createStub(DriverResult::class);
        $driverResult->method('fetchAssociative')->willReturn(false);
        $driverConnection->method('executeQuery')->willReturn(new Result($driverResult, $driverConnection));

        $connection = new PostgreSqlConnection(['table_name' => 'queue_table'], $driverConnection);
        $connection->get();
        $connection->get();
        $this->assertTrue($connection->isListening());

        return $connection;
    }
}
