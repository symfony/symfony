<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Amqp\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Messenger\Bridge\Amqp\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpFactory;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\TransportException;

#[RequiresPhpExtension('amqp')]
#[Group('time-sensitive')]
class ConnectionTest extends TestCase
{
    private const DEFAULT_EXCHANGE_NAME = 'messages';

    public function testItCannotBeConstructedWithAWrongDsn()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The given AMQP DSN is invalid.');
        Connection::fromDsn('amqp://:');
    }

    public function testUserOptionIsAliasedToLogin()
    {
        $r = new \ReflectionProperty(Connection::class, 'connectionOptions');

        $connection = new Connection(['host' => 'localhost', 'user' => 'alice'], ['name' => self::DEFAULT_EXCHANGE_NAME], [self::DEFAULT_EXCHANGE_NAME => []]);
        $options = $r->getValue($connection);
        $this->assertSame('alice', $options['login']);
        $this->assertArrayNotHasKey('user', $options);

        $connection = new Connection(['host' => 'localhost', 'user' => 'alice', 'login' => 'bob'], ['name' => self::DEFAULT_EXCHANGE_NAME], [self::DEFAULT_EXCHANGE_NAME => []]);
        $options = $r->getValue($connection);
        $this->assertSame('bob', $options['login']);
        $this->assertArrayNotHasKey('user', $options);
    }

    public function testItCanBeConstructedWithDefaults()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'localhost',
                'port' => 5672,
                'vhost' => '/',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqp://')
        );
    }

    public function testItCanBeConstructedWithAnAmqpsDsn()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'localhost',
                'port' => 5671,
                'vhost' => '/',
                'cacert' => '/etc/ssl/certs',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqps://localhost?'.
                'cacert=/etc/ssl/certs')
        );
    }

    public function testItGetsParametersFromTheDsn()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'host',
                'port' => 5672,
                'vhost' => '/',
            ], [
                'name' => 'custom',
            ], [
                'custom' => [],
            ]),
            Connection::fromDsn('amqp://host/%2f/custom')
        );
    }

    public function testItKeepsPlusSignsInTheVhost()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'host',
                'port' => 5672,
                'vhost' => 'a+b c',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqp://host/a+b%20c')
        );
    }

    public function testItGetsMultipleHostsFromTheDsn()
    {
        $this->assertEquals(
            new Connection([
                'host' => [
                    ['host' => 'node1', 'port' => 1234],
                    ['host' => 'node2', 'port' => 5673],
                    ['host' => 'node3', 'port' => 1234],
                ],
                'port' => 1234,
                'vhost' => '/',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqp://node1:1234?host[node2:5673]&host[node3]')
        );

        $this->assertEquals(
            new Connection([
                'host' => [
                    ['host' => 'node1', 'port' => 5671],
                    ['host' => 'node2', 'port' => 5671],
                ],
                'port' => 5671,
                'vhost' => '/',
                'cacert' => '/etc/ssl/certs',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqps://node1?host[node2]&cacert=/etc/ssl/certs')
        );
    }

    #[TestWith(['amqp://node1?port=1234&host[node2]', []])]
    #[TestWith(['amqp://node1?host[node2]', ['port' => 1234]])]
    #[TestWith(['amqp://localhost:5673?host[node2]', ['host' => 'node1', 'port' => 1234]])]
    public function testTheHostsOfTheDsnQueryUseTheHostAndPortOptions(string $dsn, array $options)
    {
        $this->assertEquals(
            new Connection([
                'host' => [
                    ['host' => 'node1', 'port' => 1234],
                    ['host' => 'node2', 'port' => 1234],
                ],
                'port' => 1234,
                'vhost' => '/',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn($dsn, $options)
        );
    }

    public function testTheHostQueryParameterStillOverridesTheHostOfTheDsn()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'node2',
                'port' => 5672,
                'vhost' => '/',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqp://node1?host=node2')
        );
    }

    #[TestWith(['host[node2]=1', 'Invalid AMQP DSN: query parameter "host[node2]" does not take a value.'])]
    #[TestWith(['host[node2][verify]=true', 'Invalid AMQP DSN: query parameter "host[node2]" does not take a value.'])]
    #[TestWith(['host[]=node2', 'Invalid AMQP DSN: query parameter "host" must list hosts as keys, like "host[hostname:port]".'])]
    #[TestWith(['host[node2:]', 'Invalid AMQP DSN: the port of query parameter "host[node2:]" must be an integer between 1 and 65535.'])]
    #[TestWith(['host[node2:abc]', 'Invalid AMQP DSN: the port of query parameter "host[node2:abc]" must be an integer between 1 and 65535.'])]
    #[TestWith(['host[node2:65536]', 'Invalid AMQP DSN: the port of query parameter "host[node2:65536]" must be an integer between 1 and 65535.'])]
    public function testItRejectsInvalidHostQueryParameters(string $query, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Connection::fromDsn('amqp://node1?'.$query);
    }

    public function testItConnectsToTheNextHostWhenAHostIsUnreachable()
    {
        $factory = new class($amqpConnection = $this->createStub(\AMQPConnection::class), $this->createStub(\AMQPChannel::class), $this->createStub(\AMQPQueue::class), $this->createStub(\AMQPExchange::class)) extends TestAmqpFactory {
            public array $hosts = [];

            public function createConnection(array $credentials): \AMQPConnection
            {
                $this->hosts[] = $credentials['host'].':'.$credentials['port'];

                return parent::createConnection($credentials);
            }
        };

        $amqpConnection->method('connect')->willReturnOnConsecutiveCalls($this->throwException(new \AMQPConnectionException('Oups.')), null);

        Connection::fromDsn('amqp://node1?host[node2:5673]', [], $factory)->channel();

        $this->assertSame(['node1:5672', 'node2:5673'], $factory->hosts);
    }

    public function testThePublishConnectionOfAConsumingConnectionConnectsToTheNextHostWhenAHostIsUnreachable()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpChannel->method('isConnected')->willReturn(true);
        $amqpQueue = $this->createStub(\AMQPQueue::class);
        $amqpQueue->method('getName')->willReturn('messages');
        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->once())->method('publish')->with('body');

        $factory = new class($amqpConnection, $amqpChannel, $amqpQueue, $amqpExchange) extends TestAmqpFactory {
            public array $hosts = [];

            public function createConnection(array $credentials): \AMQPConnection
            {
                $this->hosts[] = $credentials['host'];

                return parent::createConnection($credentials);
            }
        };

        $amqpConnection->method('connect')->willReturnOnConsecutiveCalls(null, $this->throwException(new \AMQPConnectionException('Oups.')), null);

        $connection = Connection::fromDsn('amqp://node1?host[node2]&prefetch_count=3&confirm_timeout=0.5', [], $factory);
        $connection->consume(['messages'], 1);
        $connection->publish('body');

        $this->assertSame(['node1', 'node1', 'node2'], $factory->hosts);
    }

    public function testItThrowsWhenNoHostIsReachable()
    {
        $this->expectException(\AMQPException::class);
        $this->expectExceptionMessage('Could not connect to the AMQP server. Please verify the provided DSN.');
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $amqpConnection->method('connect')->willThrowException(
            new \AMQPConnectionException('Oups.')
        );

        $connection = Connection::fromDsn('amqp://node1?host[node2]', [], $factory);
        $connection->channel();
    }

    public function testOverrideOptionsViaQueryParameters()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'localhost',
                'port' => 1234,
                'vhost' => 'vhost',
                'login' => 'guest',
                'password' => 'password',
            ], [
                'name' => 'exchangeName',
            ], [
                'queueName' => [],
            ]),
            Connection::fromDsn('amqp://guest:password@localhost:1234/vhost/queue?exchange[name]=exchangeName&queues[queueName]')
        );
    }

    public function testOptionsAreTakenIntoAccountAndOverwrittenByDsn()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'localhost',
                'port' => 5672,
                'vhost' => '/',
                'persistent' => 'true',
            ], [
                'name' => 'exchangeName',
            ], [
                'queueName' => [],
            ]),
            Connection::fromDsn('amqp://localhost/%2f/queue?exchange[name]=exchangeName&queues[queueName]', [
                'persistent' => 'true',
                'exchange' => ['name' => 'toBeOverwritten'],
            ])
        );
    }

    public function testExceptionIfInvalidOptionIsPassedWithDsn()
    {
        $this->expectExceptionMessage('Invalid option(s) "foo" passed to the AMQP Messenger transport.');
        Connection::fromDsn('amqp://host?foo=bar');
    }

    public function testExceptionIfInvalidOptionIsPassedAsArgument()
    {
        $this->expectExceptionMessage('Invalid option(s) "foo" passed to the AMQP Messenger transport.');
        Connection::fromDsn('amqp://host', ['foo' => 'bar']);
    }

    public function testExceptionIfInvalidQueueOptionIsPassed()
    {
        $this->expectExceptionMessage('Invalid queue option(s) "foo" passed to the AMQP Messenger transport.');
        Connection::fromDsn('amqp://host', ['queues' => ['queueName' => ['foo' => 'bar']]]);
    }

    public function testExceptionIfInvalidQueueBindingOptionIsPassed()
    {
        $this->expectExceptionMessage('Invalid binding option(s) "binding_key" passed to the AMQP Messenger transport.');
        Connection::fromDsn('amqp://host', ['queues' => ['queueName' => ['bindings' => ['exchange1' => ['binding_key' => ['key']]]]]]);
    }

    public function testExceptionIfInvalidExchangeOptionIsPassed()
    {
        $this->expectExceptionMessage('Invalid exchange option(s) "foo" passed to the AMQP Messenger transport.');
        Connection::fromDsn('amqp://host', ['exchange' => ['foo' => 'bar']]);
    }

    public function testSetsParametersOnTheQueueAndExchange()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpQueue->expects($this->once())->method('setArguments')->with([
            'x-dead-letter-exchange' => 'dead-exchange',
            'x-delay' => 100,
            'x-expires' => 150,
            'x-max-length' => 200,
            'x-max-length-bytes' => 300,
            'x-max-priority' => 4,
            'x-message-ttl' => 100,
        ]);

        $amqpExchange->expects($this->once())->method('setArguments')->with([
            'alternate-exchange' => 'alternate',
        ]);

        $dsn = 'amqp://localhost/%2f/messages?'.
            'queues[messages][arguments][x-dead-letter-exchange]=dead-exchange&'.
            'queues[messages][arguments][x-message-ttl]=100&'.
            'queues[messages][arguments][x-delay]=100&'.
            'queues[messages][arguments][x-expires]=150&'
        ;
        $connection = Connection::fromDsn($dsn, [
            'queues' => [
                'messages' => [
                    'arguments' => [
                        'x-max-length' => '200',
                        'x-max-length-bytes' => '300',
                        'x-max-priority' => '4',
                    ],
                ],
            ],
            'delay' => [
                'arguments' => [
                    'x-queue-type' => 'classic',
                    'x-message-deduplication' => true,
                ],
            ],
            'exchange' => [
                'arguments' => [
                    'alternate-exchange' => 'alternate',
                ],
            ],
        ], $factory);
        $connection->publish('body');
    }

    public static function invalidQueueArgumentsDataProvider(): iterable
    {
        $baseDsn = 'amqp://localhost/%2f/messages';

        return [
            [$baseDsn.'?queues[messages][arguments][x-delay]=not-a-number', []],
            [$baseDsn.'?queues[messages][arguments][x-expires]=not-a-number', []],
            [$baseDsn.'?queues[messages][arguments][x-max-length]=not-a-number', []],
            [$baseDsn.'?queues[messages][arguments][x-max-length-bytes]=not-a-number', []],
            [$baseDsn.'?queues[messages][arguments][x-max-priority]=not-a-number', []],
            [$baseDsn.'?queues[messages][arguments][x-message-ttl]=not-a-number', []],

            // Ensure the exception is thrown when the arguments are passed via the array options
            [$baseDsn, ['queues' => ['messages' => ['arguments' => ['x-delay' => 'not-a-number']]]]],
            [$baseDsn, ['queues' => ['messages' => ['arguments' => ['x-expires' => 'not-a-number']]]]],
            [$baseDsn, ['queues' => ['messages' => ['arguments' => ['x-max-length' => 'not-a-number']]]]],
            [$baseDsn, ['queues' => ['messages' => ['arguments' => ['x-max-length-bytes' => 'not-a-number']]]]],
            [$baseDsn, ['queues' => ['messages' => ['arguments' => ['x-max-priority' => 'not-a-number']]]]],
            [$baseDsn, ['queues' => ['messages' => ['arguments' => ['x-message-ttl' => 'not-a-number']]]]],
        ];
    }

    #[DataProvider('invalidQueueArgumentsDataProvider')]
    public function testFromDsnWithInvalidValueOnQueueArguments(string $dsn, array $options)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Integer expected for queue argument');

        Connection::fromDsn($dsn, $options);
    }

    public function testFromDsnWithInvalidQueryOptions()
    {
        $cases = [
            'heartbeat=abc' => 'Option "heartbeat" of the AMQP Messenger transport must be an integer.',
            'prefetch_count=abc' => 'Option "prefetch_count" of the AMQP Messenger transport must be an integer.',
            'sasl_method=EXTERNAL' => 'Option "sasl_method" of the AMQP Messenger transport must be an integer.',
            'read_timeout=abc' => 'Option "read_timeout" of the AMQP Messenger transport must be a number.',
            'confirm_timeout=1s' => 'Option "confirm_timeout" of the AMQP Messenger transport must be a number.',
            'confirm_timeout=-0.5' => 'Option "confirm_timeout" of the AMQP Messenger transport must be greater than or equal to zero.',
            'auto_setup=nope' => 'Option "auto_setup" of the AMQP Messenger transport must be a boolean.',
            'persistent=nope' => 'Option "persistent" of the AMQP Messenger transport must be a boolean.',
            'delay[daily_delay_queues]=nope' => 'Option "delay.daily_delay_queues" of the AMQP Messenger transport must be a boolean.',
            'queues=nope' => 'Option "queues" of the AMQP Messenger transport must be an array or a boolean.',
        ];

        foreach ($cases as $query => $message) {
            try {
                Connection::fromDsn('amqp://localhost?'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testFromDsnWithInvalidOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "heartbeat" of the AMQP Messenger transport must be an integer.');

        Connection::fromDsn('amqp://localhost', ['heartbeat' => 1.5]);
    }

    public function testNegativeConfirmTimeoutIsRejectedBeforePublishing()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "confirm_timeout" of the AMQP Messenger transport must be greater than or equal to zero.');

        new Connection(['confirm_timeout' => -1], [], []);
    }

    public function testCredentialsAreNotExposedInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $connection = Connection::fromDsn('amqp://user:s3cr3t@localhost', ['read_timeout' => -1]);

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $connection->channel();
            $this->fail('An exception should have been thrown.');
        } catch (\AMQPConnectionException $e) {
            // ext-amqp does not mark the arguments of its own constructor as sensitive
            $trace = array_filter($e->getTrace(), static fn ($frame) => \AMQPConnection::class !== ($frame['class'] ?? null));

            $this->assertStringNotContainsString('s3cr3t', json_encode($trace, \JSON_THROW_ON_ERROR));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testItUsesANormalConnectionByDefault()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createMock(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        // makes sure the channel looks connected, so it's not re-created
        $amqpChannel->expects($this->once())->method('isConnected')->willReturn(true);
        $amqpConnection->expects($this->once())->method('connect');

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body');
    }

    #[RequiresPhpExtension('posix')]
    public function testItDispatchesTheSignalsRaisedWhileFetching()
    {
        $received = false;
        $previousHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () use (&$received) { $received = true; });

        try {
            $factory = new TestAmqpFactory(
                $this->createStub(\AMQPConnection::class),
                $amqpChannel = $this->createStub(\AMQPChannel::class),
                $amqpQueue = $this->createMock(\AMQPQueue::class),
                $this->createStub(\AMQPExchange::class)
            );

            $amqpChannel->method('isConnected')->willReturn(true);
            $amqpQueue->expects($this->once())->method('get')->willReturnCallback(function () use (&$received) {
                posix_kill(posix_getpid(), \SIGUSR1);

                // the transport holds the signal back until the extension is done
                $this->assertFalse($received);

                return null;
            });

            $connection = Connection::fromDsn('amqp://localhost', [], $factory);

            $this->assertNull($connection->get('messages'));
            $this->assertTrue($received);
            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_signal(\SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    public function testItConsumesWithALongLivedConsumerWhenPrefetchCountIsSet()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        $amqpChannel->method('isConnected')->willReturn(true);
        $amqpChannel->expects($this->once())->method('setPrefetchCount')->with(7);
        $amqpQueue->method('getName')->willReturn('messages');
        $amqpQueue->method('getConnection')->willReturn($amqpConnection);

        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $consumed = [];
        $amqpQueue->expects($this->exactly(2))->method('consume')
            ->willReturnCallback(static function (?callable $callback, int $flags) use ($amqpEnvelope, $amqpQueue, &$consumed) {
                $consumed[] = $flags;

                if (null !== $callback) {
                    $callback($amqpEnvelope, $amqpQueue);
                }
            });

        $connection = Connection::fromDsn('amqp://localhost?prefetch_count=7', [], $factory);

        $this->assertSame(7, $connection->getPrefetchCount());
        $this->assertSame([['messages', $amqpEnvelope]], $connection->consume(['messages'], 1));
        $this->assertSame([\AMQP_NOPARAM, \AMQP_JUST_CONSUME], $consumed);
    }

    #[DataProvider('provideReadTimeouts')]
    public function testConsumingBoundsTheReadTimeout(string $dsn, float|string|null $expectedReadTimeout)
    {
        $factory = new class($this->createStub(\AMQPConnection::class), $this->createStub(\AMQPChannel::class), $this->createStub(\AMQPQueue::class), $this->createStub(\AMQPExchange::class)) extends TestAmqpFactory {
            public array $credentials = [];

            public function createConnection(array $credentials): \AMQPConnection
            {
                $this->credentials = $credentials;

                return parent::createConnection($credentials);
            }
        };

        Connection::fromDsn($dsn, [], $factory)->channel();

        $this->assertSame($expectedReadTimeout, $factory->credentials['read_timeout'] ?? null);
    }

    public static function provideReadTimeouts(): iterable
    {
        yield 'unbounded by default' => ['amqp://localhost', null];
        yield 'bounded when consuming' => ['amqp://localhost?prefetch_count=7', 1.0];
        yield 'kept when set' => ['amqp://localhost?prefetch_count=7&read_timeout=2.5', 2.5];
        yield 'bounded when set to zero' => ['amqp://localhost?prefetch_count=7&read_timeout=0', 1.0];
    }

    public function testConsumingRequiresAPrefetchCount()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Consuming requires the "prefetch_count" option to be set on the transport.');

        Connection::fromDsn('amqp://localhost')->consume(['messages'], 1);
    }

    public function testItAllowsToUseAPersistentConnection()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createMock(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        // makes sure the channel looks connected, so it's not re-created
        $amqpChannel->expects($this->once())->method('isConnected')->willReturn(true);
        $amqpConnection->expects($this->once())->method('pconnect');

        $connection = Connection::fromDsn('amqp://localhost?persistent=true', [], $factory);
        $connection->publish('body');
    }

    public function testItReadsThePersistentOptionAsABoolean()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        foreach (['connect', 'pconnect', 'disconnect', 'pdisconnect'] as $method) {
            $amqpConnection->method($method)->willReturnCallback(static function () use (&$calls, $method) {
                $calls[] = $method;
            });
        }
        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpChannel->method('getConnection')->willReturn($amqpConnection);
        $factory = new TestAmqpFactory($amqpConnection, $amqpChannel, $this->createStub(\AMQPQueue::class), $this->createStub(\AMQPExchange::class));

        $getCalls = static function (Connection $connection) use (&$calls): array {
            $calls = [];
            $connection->channel();
            (new \ReflectionProperty($connection, 'lastActivityTime'))->setValue($connection, time() - 3);
            $connection->channel();

            return $calls;
        };

        $cases = [
            'persistent=true' => true,
            'persistent=yes' => true,
            'persistent=on' => true,
            'persistent=1' => true,
            'persistent=false' => false,
            'persistent=no' => false,
            'persistent=off' => false,
            'persistent=0' => false,
            'persistent=' => false,
        ];

        foreach ($cases as $query => $persistent) {
            $expected = $persistent ? ['pconnect', 'pdisconnect'] : ['connect', 'disconnect'];
            $this->assertSame($expected, $getCalls(Connection::fromDsn('amqp://localhost?heartbeat=1&'.$query, [], $factory)), $query);
        }

        $this->assertSame(['pconnect', 'pdisconnect'], $getCalls(Connection::fromDsn('amqp://localhost?heartbeat=1', ['persistent' => true], $factory)));
        $this->assertSame(['connect', 'disconnect'], $getCalls(Connection::fromDsn('amqp://localhost?heartbeat=1', ['persistent' => false], $factory)));
        $this->assertSame(['connect', 'disconnect'], $getCalls(Connection::fromDsn('amqp://localhost?heartbeat=1', ['persistent' => null], $factory)));
        $this->assertSame(['connect', 'disconnect'], $getCalls(new Connection(['heartbeat' => 1, 'persistent' => 'false'], [], [], $factory)));
    }

    public function testItSetupsTheConnectionWithDefaults()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpExchange->expects($this->once())->method('publish')->with('body', null, \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);
        $amqpQueue->expects($this->once())->method('declareQueue');
        $amqpQueue->expects($this->once())->method('bind')->with(self::DEFAULT_EXCHANGE_NAME, null);

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body');
    }

    public function testItSetupsTheConnection()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpQueue0 = $this->createMock(\AMQPQueue::class);
        $amqpQueue1 = $this->createMock(\AMQPQueue::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);
        $factory->method('createExchange')->willReturn($amqpExchange);

        $factory
            ->method('createQueue')
            ->willReturn($amqpQueue0, $amqpQueue1);

        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpExchange->expects($this->once())->method('publish')->with('body', 'routing_key', \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);
        $amqpQueue0->expects($this->once())->method('declareQueue');
        $amqpQueue0->expects($this->exactly(2))->method('bind')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key0', []],
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key1', []],
                ];

                $expectedArgs = array_shift($series);
                $this->assertSame($expectedArgs, $args);
            })
        ;
        $amqpQueue1->expects($this->once())->method('declareQueue');
        $amqpQueue1->expects($this->exactly(2))->method('bind')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key2', []],
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key3', []],
                ];

                $expectedArgs = array_shift($series);
                $this->assertSame($expectedArgs, $args);
            })
        ;

        $dsn = 'amqp://localhost?'.
            'exchange[default_publish_routing_key]=routing_key&'.
            'queues[queue0][binding_keys][0]=binding_key0&'.
            'queues[queue0][binding_keys][1]=binding_key1&'.
            'queues[queue1][binding_keys][0]=binding_key2&'.
            'queues[queue1][binding_keys][1]=binding_key3';

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->publish('body');
    }

    public function testItSetupsTheTTLConnection()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpQueue0 = $this->createMock(\AMQPQueue::class);
        $amqpQueue1 = $this->createMock(\AMQPQueue::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);
        $factory->method('createExchange')->willReturn($amqpExchange);
        $factory
            ->method('createQueue')
            ->willReturn($amqpQueue0, $amqpQueue1);

        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpExchange->expects($this->once())->method('publish')->with('body', 'routing_key', \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);
        $amqpQueue0->expects($this->once())->method('declareQueue');
        $amqpQueue0->expects($this->exactly(2))->method('bind')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key0', []],
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key1', []],
                ];

                $expectedArgs = array_shift($series);
                $this->assertSame($expectedArgs, $args);
            })
        ;
        $amqpQueue1->expects($this->once())->method('declareQueue');
        $amqpQueue1->expects($this->exactly(2))->method('bind')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key2', []],
                    [self::DEFAULT_EXCHANGE_NAME, 'binding_key3', []],
                ];

                $expectedArgs = array_shift($series);
                $this->assertSame($expectedArgs, $args);
            })
        ;

        $dsn = 'amqps://localhost?'.
            'cacert=/etc/ssl/certs&'.
            'exchange[default_publish_routing_key]=routing_key&'.
            'queues[queue0][binding_keys][0]=binding_key0&'.
            'queues[queue0][binding_keys][1]=binding_key1&'.
            'queues[queue1][binding_keys][0]=binding_key2&'.
            'queues[queue1][binding_keys][1]=binding_key3';

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->publish('body');
    }

    public function testQueueBindingArguments()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpQueue = $this->createMock(\AMQPQueue::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);
        $factory->method('createExchange')->willReturn($amqpExchange);
        $factory->method('createQueue')->willReturn($amqpQueue);

        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpExchange->expects($this->once())->method('publish')->with('body', null, \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);
        $amqpQueue->expects($this->once())->method('declareQueue');
        $amqpQueue->expects($this->exactly(1))->method('bind')->with(self::DEFAULT_EXCHANGE_NAME, null, ['x-match' => 'all']);

        $dsn = 'amqp://localhost?exchange[type]=headers'.
            '&queues[queue0][binding_arguments][x-match]=all';

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->publish('body');
    }

    public function testQueueAdditionalBindings()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $amqpQueue->expects($this->once())->method('declareQueue');
        $amqpQueue->expects($this->exactly(5))->method('bind')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    ['exchange0', null, []],
                    ['exchange1', null, []],
                    ['exchange2', 'binding_key0', []],
                    ['exchange2', 'binding_key1', []],
                    ['exchange3', null, ['x-match' => 'all']],
                ];

                $expectedArgs = array_shift($series);
                $this->assertSame($expectedArgs, $args);
            })
        ;

        $dsn = 'amqp://localhost?exchange[name]=exchange0'.
            '&queues[queueName][bindings][exchange1]'.
            '&queues[queueName][bindings][exchange2][binding_keys][0]=binding_key0'.
            '&queues[queueName][bindings][exchange2][binding_keys][1]=binding_key1'.
            '&queues[queueName][bindings][exchange3][binding_arguments][x-match]=all';

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->setup();
    }

    public function testQueueAdditionalBindingsWithTheDefaultExchange()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $amqpQueue->expects($this->once())->method('declareQueue');
        $amqpQueue->expects($this->once())->method('bind')->with('exchange1', null, []);

        $connection = Connection::fromDsn('amqp://localhost?exchange[name]=&queues[queueName][bindings][exchange1]', [], $factory);
        $connection->setup();
    }

    public function testExchangeBindingArguments()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpExchange->expects($this->exactly(4))->method('bind')
            ->willReturnCallback(function (...$args) {
                static $series = [
                    ['exchange0', 'binding_key0', ['x-match' => 'all']],
                    ['exchange0', 'binding_key1', ['x-match' => 'all']],
                    ['exchange1', 'binding_key2', ['x-match' => 'any']],
                    ['exchange1', 'binding_key3', ['x-match' => 'any']],
                ];

                $expectedArgs = array_shift($series);
                $this->assertSame($expectedArgs, $args);
            })
        ;
        $amqpExchange->expects($this->once())->method('publish')->with('body', null, \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);

        $dsn = 'amqp://localhost?exchange[type]=headers'.
            '&exchange[bindings][exchange0][binding_arguments][x-match]=all'.
            '&exchange[bindings][exchange0][binding_keys][0]=binding_key0'.
            '&exchange[bindings][exchange0][binding_keys][1]=binding_key1'.
            '&exchange[bindings][exchange1][binding_arguments][x-match]=any'.
            '&exchange[bindings][exchange1][binding_keys][0]=binding_key2'.
            '&exchange[bindings][exchange1][binding_keys][1]=binding_key3';

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->publish('body');
    }

    public function testNoBindingKeysInExchangeBindings()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "binding_keys" option must be set to a non-empty array for exchange "exchange0".');

        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $dsn = 'amqp://localhost?exchange[type]=headers'.
            '&exchange[bindings][exchange0][binding_arguments][x-match]=all';

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->publish('body');
    }

    public function testItCanDisableTheSetup()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->never())->method('declareExchange');
        $amqpQueue->expects($this->never())->method('declareQueue');
        $amqpQueue->expects($this->never())->method('bind');

        $connection = Connection::fromDsn('amqp://localhost', ['auto_setup' => 'false'], $factory);
        $connection->publish('body');

        $connection = Connection::fromDsn('amqp://localhost', ['auto_setup' => false], $factory);
        $connection->publish('body');

        $connection = Connection::fromDsn('amqp://localhost?auto_setup=false', [], $factory);
        $connection->publish('body');
    }

    public function testItSetupQueuesOnce()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpQueue->expects($this->once())->method('declareQueue');
        $amqpQueue->expects($this->once())->method('bind');

        $connection = Connection::fromDsn('amqp://localhost', ['auto_setup' => true], $factory);
        $connection->publish('body');
        $connection->publish('body');
    }

    public function testItKeepsConnectionAlive()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $amqpChannel->expects($this->once())->method('qos')->with(0, 0);

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->keepalive();
    }

    public function testAutoSetupWithDelayDeclaresExchangeQueuesAndDelay()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);

        $amqpQueue = $this->createMock(\AMQPQueue::class);
        $factory
            ->method('createQueue')
            ->willReturn($amqpQueue, $this->createStub(\AMQPQueue::class));

        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $factory->method('createExchange')->willReturn($amqpExchange, $delayExchange);

        $amqpExchange->expects($this->once())->method('setName')->with(self::DEFAULT_EXCHANGE_NAME);
        $amqpExchange->expects($this->once())->method('declareExchange');
        $amqpQueue->expects($this->once())->method('setName')->with(self::DEFAULT_EXCHANGE_NAME);
        $amqpQueue->expects($this->once())->method('declareQueue');

        $delayExchange->expects($this->once())->method('setName')->with('delays');
        $delayExchange->expects($this->once())->method('declareExchange');
        $delayExchange->expects($this->once())->method('publish');

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('{}', ['x-some-headers' => 'foo'], 5000);
    }

    public function testItDelaysTheMessage()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_delay', \AMQP_NOPARAM, [
                'headers' => ['x-some-headers' => 'foo'],
                'delivery_mode' => 2,
                'timestamp' => time(),
            ]);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__5000_delay');

        $connection->publish('{}', ['x-some-headers' => 'foo'], 5000);
    }

    public function testItDelaysTheMessageThroughTheDefaultExchangeWithoutBindingTheDelayQueue()
    {
        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($this->createStub(\AMQPConnection::class));
        $factory->method('createChannel')->willReturn($this->createStub(\AMQPChannel::class));

        $delayQueue = $this->createMock(\AMQPQueue::class);
        $delayQueue->expects($this->once())->method('setName')->with('delay_messages__5000_delay');
        $delayQueue->expects($this->once())->method('declareQueue');
        $delayQueue->expects($this->never())->method('bind');
        $factory->method('createQueue')->willReturn($this->createStub(\AMQPQueue::class), $delayQueue);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())->method('setName')->with('');
        $delayExchange->expects($this->never())->method('declareExchange');
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_delay', \AMQP_NOPARAM, [
                'headers' => [],
                'delivery_mode' => 2,
                'timestamp' => time(),
            ]);
        $factory->method('createExchange')->willReturn($this->createStub(\AMQPExchange::class), $delayExchange);

        $connection = Connection::fromDsn('amqp://localhost?delay[exchange_name]=', [], $factory);
        $connection->publish('{}', [], 5000);
    }

    public function testSetupDoesNotDeclareTheDefaultExchangeUsedForDelays()
    {
        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($this->createStub(\AMQPConnection::class));
        $factory->method('createChannel')->willReturn($this->createStub(\AMQPChannel::class));
        $factory->method('createQueue')->willReturn($this->createStub(\AMQPQueue::class));

        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->once())->method('declareExchange');
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->never())->method('declareExchange');
        $factory->method('createExchange')->willReturn($amqpExchange, $delayExchange);

        $connection = Connection::fromDsn('amqp://localhost', ['delay' => ['exchange_name' => '']], $factory);
        $connection->setup();
    }

    public function testItRoundsTheDelayUpToTheConfiguredGranularity()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__6000_delay', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__6000_delay', false, 6000, ['granularity' => 1000]);

        $connection->publish('{}', [], 5200);
    }

    public function testTheDelayGranularityIsNormalizedToAnInteger()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__6000_delay', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__6000_delay', false, 6000, ['granularity' => '1000']);

        $connection->publish('{}', [], 5200);
    }

    public function testADelayOnTheGranularityGridIsLeftUnchanged()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_delay', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__5000_delay', false, 5000, ['granularity' => 1000]);

        $connection->publish('{}', [], 5000);
    }

    public function testItRoundsTheDelayUpToTwoSignificantDigitsByDefault()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5300_delay', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__5300_delay', false, 5300);

        $connection->publish('{}', [], 5234);
    }

    public function testTheDefaultDelayGranularityScalesWithTheDelay()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__53000_delay', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__53000_delay', false, 53000);

        $connection->publish('{}', [], 52345);
    }

    public function testTheDelayRoundingIsDisabledByAGranularityOfOne()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5234_delay', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__5234_delay', false, 5234, ['granularity' => 1]);

        $connection->publish('{}', [], 5234);
    }

    public function testItThrowsWhenTheDelayGranularityIsNotPositive()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "delay.granularity" option of the AMQP Messenger transport must be a positive integer, "0" given.');

        Connection::fromDsn('amqp://localhost?delay[granularity]=0');
    }

    public function testItPublishesImmediatelyWithNegativeDelay()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createMock(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpQueue->expects($this->once())->method('setName')->with('messages');
        $amqpQueue->expects($this->never())->method('setArguments');

        $amqpQueue->expects($this->once())->method('declareQueue');
        $amqpQueue->expects($this->once())->method('bind')->with('messages');

        $amqpExchange->expects($this->once())
            ->method('publish')
            ->with('{}', null, \AMQP_NOPARAM, [
                'headers' => [
                    'x-some-headers' => 'foo',
                ],
                'delivery_mode' => 2,
                'timestamp' => time(),
            ]);

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);

        $connection->publish('{}', ['x-some-headers' => 'foo'], -5000);
    }

    public function testDailyDelayQueueKeepsItsRoutingKeyAcrossMidnight()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $queue = $this->createMock(\AMQPQueue::class),
            $exchange = $this->createMock(\AMQPExchange::class)
        );

        ClockMock::withClockMock(strtotime('2026-01-01 23:59:59'));
        $key = 'delay_messages__5000_delay_2026-01-01';
        $queue->expects($this->once())->method('bind')->with('delays', $key)->willReturnCallback(static function () {
            ClockMock::withClockMock(time() + 2);
        });
        $exchange->expects($this->once())->method('publish')->with('{}', $key);

        $connection = Connection::fromDsn('amqp://localhost?auto_setup=0&delay[daily_delay_queues]=1', [], $factory);
        $connection->publish('{}', [], 5000);
    }

    public function testItDelaysTheMessageWithDailyDelayQueues()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $date = date('Y-m-d');
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', "delay_messages__5000_delay_$date", \AMQP_NOPARAM, [
                'headers' => ['x-some-headers' => 'foo'],
                'delivery_mode' => 2,
                'timestamp' => time(),
            ]);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, "delay_messages__5000_delay_$date", true);

        $connection->publish('{}', ['x-some-headers' => 'foo'], 5000);
    }

    public function testItRetriesTheMessage()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_retry', \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, '', 'delay_messages__5000_retry');

        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpStamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, null, '');
        $connection->publish('{}', [], 5000, $amqpStamp);
    }

    public function testItDoesNotPublishTheExpirationIntoTheDelayQueue()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_delay', \AMQP_NOPARAM, [
                'app_id' => 'app',
                'headers' => [],
                'delivery_mode' => 2,
                'timestamp' => time(),
            ]);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__5000_delay');

        $connection->publish('{}', [], 5000, new AmqpStamp(null, \AMQP_NOPARAM, ['app_id' => 'app', 'expiration' => '100']));
    }

    public function testItDoesNotPublishTheExpirationOfARetriedMessageIntoTheDelayQueue()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_retry', \AMQP_NOPARAM, $this->callback(function (array $attributes) {
                $this->assertArrayNotHasKey('expiration', $attributes);

                return true;
            }));
        $connection = $this->createDelayOrRetryConnection($delayExchange, '', 'delay_messages__5000_retry');

        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getExpiration')->willReturn('100');
        $connection->publish('{}', [], 5000, AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, null, ''));
    }

    public function testItRetriesTheMessageWithDailyDelayQueues()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $date = date('Y-m-d');
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', "delay_messages__5000_retry_$date", \AMQP_NOPARAM);
        $connection = $this->createDelayOrRetryConnection($delayExchange, '', "delay_messages__5000_retry_$date", true);

        $amqpStamp = AmqpStamp::createFromAmqpEnvelope($this->createStub(\AMQPEnvelope::class), null, '');
        $connection->publish('{}', [], 5000, $amqpStamp);
    }

    public function testItRetriesTheMessageWithoutDelayThroughTheDefaultExchange()
    {
        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($this->createStub(\AMQPConnection::class));
        $factory->method('createChannel')->willReturn($this->createStub(\AMQPChannel::class));
        $factory->method('createQueue')->willReturn($this->createStub(\AMQPQueue::class));

        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->never())->method('publish');
        $defaultExchange = $this->createMock(\AMQPExchange::class);
        $defaultExchange->expects($this->once())->method('setName')->with('');
        $defaultExchange->expects($this->once())->method('publish')->with('{}', 'original_queue');
        $factory->method('createExchange')->willReturn($amqpExchange, $defaultExchange);

        $connection = Connection::fromDsn('amqp://localhost?exchange[default_publish_routing_key]=routing_key', [], $factory);

        $amqpStamp = AmqpStamp::createFromAmqpEnvelope($this->createStub(\AMQPEnvelope::class), null, 'original_queue');
        $connection->publish('{}', [], 0, $amqpStamp);
    }

    public function testDailyDelayQueuesOptionIsNormalizedToBoolean()
    {
        $delayExchange = $this->createMock(\AMQPExchange::class);
        $delayExchange->expects($this->once())
            ->method('publish')
            ->with('{}', 'delay_messages__5000_delay', \AMQP_NOPARAM, [
                'headers' => ['x-some-headers' => 'foo'],
                'delivery_mode' => 2,
                'timestamp' => time(),
            ]);
        $connection = $this->createDelayOrRetryConnection($delayExchange, self::DEFAULT_EXCHANGE_NAME, 'delay_messages__5000_delay', 'false');

        $connection->publish('{}', ['x-some-headers' => 'foo'], 5000);
    }

    public function testItDelaysTheMessageWithADifferentRoutingKeyAndTTLs()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);

        $delayQueue = $this->createMock(\AMQPQueue::class);
        $factory->method('createQueue')->willReturn($this->createStub(\AMQPQueue::class), $delayQueue);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $factory->method('createExchange')->willReturn($this->createStub(\AMQPExchange::class), $delayExchange);

        $connectionOptions = [
            'retry' => [
                'dead_routing_key' => 'my_dead_routing_key',
            ],
        ];

        $connection = Connection::fromDsn('amqp://localhost', $connectionOptions, $factory);

        $delayQueue->expects($this->once())->method('setName')->with('delay_messages__120000_delay');
        $delayQueue->expects($this->once())->method('setArguments')->with([
            'x-message-ttl' => 120000,
            'x-expires' => 120000 + 10000,
            'x-dead-letter-exchange' => self::DEFAULT_EXCHANGE_NAME,
            'x-dead-letter-routing-key' => '',
        ]);

        $delayQueue->expects($this->once())->method('declareQueue');
        $delayQueue->expects($this->once())->method('bind')->with('delays', 'delay_messages__120000_delay');

        $delayExchange->expects($this->once())->method('publish')->with('{}', 'delay_messages__120000_delay', \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);
        $connection->publish('{}', [], 120000);
    }

    public function testNoCredentialLeakageWhenConnectionFails()
    {
        $this->expectException(\AMQPException::class);
        $this->expectExceptionMessage('Could not connect to the AMQP server. Please verify the provided DSN.');
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        $amqpConnection->method('connect')->willThrowException(
            new \AMQPConnectionException('Oups.')
        );

        $connection = Connection::fromDsn('amqp://user:secretpassword@localhost', [], $factory);
        $connection->channel();
    }

    public function testNoCaCertOnSslConnectionFromDsn()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No CA certificate has been provided. Set "amqp.cacert" in your php.ini or pass the "cacert" parameter in the DSN to use SSL. Alternatively, you can use amqp:// to use without SSL.');

        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        $oldCaCertValue = ini_set('amqp.cacert', '');

        try {
            Connection::fromDsn('amqps://', [], $factory);
        } finally {
            ini_set('amqp.cacert', $oldCaCertValue);
        }
    }

    public function testNoCaCertOnSslConnectionWhenCaCertIsFalse()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No CA certificate has been provided.');

        $oldCaCertValue = ini_set('amqp.cacert', '');

        try {
            Connection::fromDsn('amqps://', ['cacert' => false]);
        } finally {
            ini_set('amqp.cacert', $oldCaCertValue);
        }
    }

    public function testAmqpStampHeadersAreUsed()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('publish')->with('body', null, \AMQP_NOPARAM, ['headers' => ['Foo' => 'X', 'Bar' => 'Y'], 'delivery_mode' => 2, 'timestamp' => time()]);

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body', ['Foo' => 'X'], 0, new AmqpStamp(null, \AMQP_NOPARAM, ['headers' => ['Bar' => 'Y']]));
    }

    public function testAmqpStampDeliveryModeIsUsed()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('publish')->with('body', null, \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 1, 'timestamp' => time()]);

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body', [], 0, new AmqpStamp(null, \AMQP_NOPARAM, ['delivery_mode' => 1]));
    }

    public function testItCanPublishWithTheDefaultRoutingKey()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('publish')->with('body', 'routing_key');

        $connection = Connection::fromDsn('amqp://localhost?exchange[default_publish_routing_key]=routing_key', [], $factory);
        $connection->publish('body');
    }

    public function testItCanPublishWithASuppliedRoutingKey()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('publish')->with('body', 'routing_key');

        $connection = Connection::fromDsn('amqp://localhost?exchange[default_publish_routing_key]=default_routing_key', [], $factory);
        $connection->publish('body', [], 0, new AmqpStamp('routing_key'));
    }

    public function testItDelaysTheMessageWithTheInitialSuppliedRoutingKeyAsArgument()
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);

        $delayQueue = $this->createMock(\AMQPQueue::class);
        $factory->method('createQueue')->willReturn($this->createStub(\AMQPQueue::class), $delayQueue);

        $delayExchange = $this->createMock(\AMQPExchange::class);
        $factory->method('createExchange')->willReturn($this->createStub(\AMQPExchange::class), $delayExchange);

        $connectionOptions = [
            'retry' => [
                'dead_routing_key' => 'my_dead_routing_key',
            ],
        ];

        $connection = Connection::fromDsn('amqp://localhost', $connectionOptions, $factory);

        $delayQueue->expects($this->once())->method('setName')->with('delay_messages_routing_key_120000_delay');
        $delayQueue->expects($this->once())->method('setArguments')->with([
            'x-message-ttl' => 120000,
            'x-expires' => 120000 + 10000,
            'x-dead-letter-exchange' => self::DEFAULT_EXCHANGE_NAME,
            'x-dead-letter-routing-key' => 'routing_key',
        ]);

        $delayQueue->expects($this->once())->method('declareQueue');
        $delayQueue->expects($this->once())->method('bind')->with('delays', 'delay_messages_routing_key_120000_delay');

        $delayExchange->expects($this->once())->method('publish')->with('{}', 'delay_messages_routing_key_120000_delay', \AMQP_NOPARAM, ['headers' => [], 'delivery_mode' => 2, 'timestamp' => time()]);
        $connection->publish('{}', [], 120000, new AmqpStamp('routing_key'));
    }

    public function testItCanPublishWithCustomFlagsAndAttributes()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->once())->method('publish')->with(
            'body',
            'routing_key',
            \AMQP_IMMEDIATE,
            ['delivery_mode' => 2, 'headers' => ['type' => DummyMessage::class], 'timestamp' => time()]
        );

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body', ['type' => DummyMessage::class], 0, new AmqpStamp('routing_key', \AMQP_IMMEDIATE, ['delivery_mode' => 2]));
    }

    public function testItPublishMessagesWithoutWaitingForConfirmation()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        $amqpChannel->expects($this->never())->method('waitForConfirm')->with(0.5);

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body');
    }

    public function testItPublishMessagesWithoutWaitingForConfirmationWhenConfirmTimeoutIsEmpty()
    {
        $factory = new TestAmqpFactory($this->createStub(\AMQPConnection::class), $amqpChannel = $this->createMock(\AMQPChannel::class), $this->createStub(\AMQPQueue::class), $this->createStub(\AMQPExchange::class));

        $amqpChannel->expects($this->never())->method('confirmSelect');
        $amqpChannel->expects($this->never())->method('waitForConfirm');

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=', [], $factory);
        $connection->publish('body');
    }

    public function testSetChannelToConfirmMessage()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        $amqpChannel->expects($this->once())->method('confirmSelect');
        $amqpChannel->expects($this->once())->method('setConfirmCallback');
        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);
        $connection->setup();
    }

    public function testItCanPublishAndWaitForConfirmation()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createStub(\AMQPExchange::class)
        );

        $amqpChannel->expects($this->once())->method('waitForConfirm')->with(0.5);

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);
        $connection->publish('body');
    }

    public function testALateAckIsNotTakenForTheConfirmOfTheNextMessage()
    {
        $connection = $this->createConfirmingConnection([[], [['ack', 1], ['nack', 2]]]);

        try {
            $connection->publish('m1');
            $this->fail('The confirm of the first message should have timed out.');
        } catch (\AMQPQueueException) {
        }

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Message publication failed due to a negative acknowledgment (nack) from the broker.');

        $connection->publish('m2');
    }

    public function testALateNackDoesNotFailTheNextMessage()
    {
        $connection = $this->createConfirmingConnection([[], [['nack', 1], ['ack', 2]]]);

        try {
            $connection->publish('m1');
            $this->fail('The confirm of the first message should have timed out.');
        } catch (\AMQPQueueException) {
        }

        $connection->publish('m2');
    }

    public function testConfirmsAreCountedFromOneOnANewChannel()
    {
        $connection = $this->createConfirmingConnection([[['ack', 1]], [['ack', 1]]], [true, false]);

        $connection->publish('m1');
        $connection->publish('m2');
    }

    public function testPublishBatchWaitsForTheConfirmsOnce()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createConfirmingChannel([[['ack', 3, true]]]),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->exactly(3))->method('publish');

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);

        $this->assertSame([], $connection->publishBatch(['a' => ['a', [], 0, null], 'b' => ['b', [], 0, null], 'c' => ['c', [], 0, null]]));
    }

    public function testPublishBatchWaitsAgainWhenTheWaitEndsBeforeAllMessagesAreConfirmed()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createConfirmingChannel([[['ack', 1, false]], [['ack', 2, false]]]),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);

        $this->assertSame([], $connection->publishBatch([['a', [], 0, null], ['b', [], 0, null]]));
    }

    public function testPublishBatchTellsWhichMessagesWereNacked()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createConfirmingChannel([[['nack', 3, false], ['ack', 2, true], ['nack', 4, false]]]),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);
        $exceptions = $connection->publishBatch(['a' => ['a', [], 0, null], 'b' => ['b', [], 0, null], 'c' => ['c', [], 0, null], 'd' => ['d', [], 0, null]]);

        $this->assertSame(['c', 'd'], array_keys($exceptions));
        $this->assertInstanceOf(TransportException::class, $exceptions['c']);
        $this->assertSame('Message publication failed due to a negative acknowledgment (nack) from the broker.', $exceptions['c']->getMessage());
        $this->assertInstanceOf(TransportException::class, $exceptions['d']);
    }

    public function testPublishBatchReportsTheUnconfirmedMessagesWhenTheWaitTimesOut()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createConfirmingChannel([[['ack', 1, false], $timeout = new \AMQPQueueException('Wait timeout exceed')]]),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);
        $exceptions = $connection->publishBatch([['a', [], 0, null], ['b', [], 0, null], ['c', [], 0, null]]);

        $this->assertSame([1, 2], array_keys($exceptions));
        $this->assertSame($exceptions[1], $exceptions[2]);
        $this->assertInstanceOf(TransportException::class, $exceptions[1]);
        $this->assertSame('Wait timeout exceed', $exceptions[1]->getMessage());
        $this->assertSame($timeout, $exceptions[1]->getPrevious());
    }

    public function testPublishBatchCountsTheMessagesPublishedBeforeOnTheChannel()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createConfirmingChannel([[['ack', 1, false]], [['ack', 2, false], ['nack', 3, false]]]),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);
        $connection->publish('first');

        $this->assertSame(['b'], array_keys($connection->publishBatch(['a' => ['a', [], 0, null], 'b' => ['b', [], 0, null]])));
    }

    public function testPublishBatchPublishesTheUnconfirmedMessagesAgainAfterAConnectionException()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createConfirmingChannel([[['ack', 1, false], new \AMQPConnectionException('a socket error occurred')], [['ack', 2, true]]]),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $published = [];
        $amqpExchange->expects($this->exactly(5))->method('publish')->willReturnCallback(static function (string $body) use (&$published) {
            $published[] = $body;
        });

        $connection = Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);

        $this->assertSame([], $connection->publishBatch([['a', [], 0, null], ['b', [], 0, null], ['c', [], 0, null]]));
        $this->assertSame(['a', 'b', 'c', 'b', 'c'], $published);
    }

    public function testPublishBatchWithoutConfirms()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createMock(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpChannel->expects($this->never())->method('waitForConfirm');
        $amqpExchange->expects($this->exactly(2))->method('publish');

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);

        $this->assertSame([], $connection->publishBatch([['a', [], 0, null], ['b', [], 0, null]]));
    }

    public function testPublishBatchWithoutConfirmsStopsAtTheFirstFailure()
    {
        $factory = new TestAmqpFactory(
            $this->createStub(\AMQPConnection::class),
            $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->exactly(2))->method('publish')->willReturnCallback(static function (string $body) {
            if ('b' === $body) {
                throw new \AMQPChannelException('Could not publish.');
            }
        });

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $exceptions = $connection->publishBatch(['a' => ['a', [], 0, null], 'b' => ['b', [], 0, null], 'c' => ['c', [], 0, null]]);

        $this->assertSame(['b', 'c'], array_keys($exceptions));
        $this->assertSame($exceptions['b'], $exceptions['c']);
        $this->assertInstanceOf(TransportException::class, $exceptions['b']);
        $this->assertSame('Could not publish.', $exceptions['b']->getMessage());
    }

    public function testItCanBeConstructedWithTLSOptionsAndNonTLSDsn()
    {
        $this->assertEquals(
            new Connection([
                'host' => 'localhost',
                'port' => 5672,
                'vhost' => '/',
            ], [
                'name' => self::DEFAULT_EXCHANGE_NAME,
            ], [
                self::DEFAULT_EXCHANGE_NAME => [],
            ]),
            Connection::fromDsn('amqp://', [
                'cacert' => 'foobar',
                'cert' => 'foobar',
                'key' => 'foobar',
                'verify' => false,
            ])
        );
    }

    public function testItReadsTheVerifyOptionAsABoolean()
    {
        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturnCallback(function (array $credentials) use (&$connectionOptions) {
            $connectionOptions = $credentials;

            return $this->createStub(\AMQPConnection::class);
        });
        $factory->method('createChannel')->willReturn($this->createStub(\AMQPChannel::class));

        $cases = [
            'verify=true' => true,
            'verify=yes' => true,
            'verify=on' => true,
            'verify=1' => true,
            'verify=false' => false,
            'verify=no' => false,
            'verify=off' => false,
            'verify=0' => false,
            'verify=' => false,
        ];

        foreach ($cases as $query => $verify) {
            Connection::fromDsn('amqps://localhost?cacert=/etc/ssl/certs&'.$query, [], $factory)->channel();
            $this->assertSame($verify, $connectionOptions['verify'], $query);
        }

        Connection::fromDsn('amqps://localhost?cacert=/etc/ssl/certs', ['verify' => 'true'], $factory)->channel();
        $this->assertTrue($connectionOptions['verify']);

        Connection::fromDsn('amqps://localhost?cacert=/etc/ssl/certs', ['verify' => null], $factory)->channel();
        $this->assertArrayNotHasKey('verify', $connectionOptions);
    }

    public function testItRejectsInvalidVerifyOptions()
    {
        foreach (['verify=ture', 'verify=2', 'verify[]=1'] as $query) {
            try {
                Connection::fromDsn('amqps://localhost?cacert=/etc/ssl/certs&'.$query);
                $this->fail('"'.$query.'" should have been rejected.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Option "verify" of the AMQP Messenger transport must be a boolean.', $e->getMessage());
            }
        }
    }

    public function testTheAmqpExtensionGetsTheVerifyOption()
    {
        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturnCallback(function (array $credentials) use (&$verify) {
            $verify = (new AmqpFactory())->createConnection($credentials)->getVerify();

            return $this->createStub(\AMQPConnection::class);
        });
        $factory->method('createChannel')->willReturn($this->createStub(\AMQPChannel::class));

        $cases = [
            'verify=true' => true,
            'verify=yes' => true,
            'verify=on' => true,
            'verify=1' => true,
            'verify=false' => false,
            'verify=no' => false,
            'verify=off' => false,
            'verify=0' => false,
        ];

        foreach ($cases as $query => $expected) {
            Connection::fromDsn('amqps://localhost?cacert=/etc/ssl/certs&'.$query, [], $factory)->channel();
            $this->assertSame($expected, $verify, $query);
        }

        Connection::fromDsn('amqps://localhost?cacert=/etc/ssl/certs', ['verify' => null], $factory)->channel();
        $this->assertSame((new AmqpFactory())->createConnection([])->getVerify(), $verify);
    }

    public function testItCanRetryPublishWhenAMQPConnectionExceptionIsThrown()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->exactly(2))
            ->method('publish')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new \AMQPConnectionException('a socket error occurred')),
                null
            );

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body');
    }

    public function testItCanRetryPublishWithDelayWhenAMQPConnectionExceptionIsThrown()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $amqpExchange->expects($this->exactly(2))
            ->method('publish')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new \AMQPConnectionException('a socket error occurred')),
                null
            );

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body', [], 5000);
    }

    public function testItDoesNotReconnectWhileMessageIsInFlightWhenHeartbeatExpires()
    {
        $connected = true;

        $amqpConnection = $this->createMock(\AMQPConnection::class);
        $amqpConnection->expects($this->never())->method('disconnect');
        $amqpConnection->expects($this->never())->method('pdisconnect');
        $amqpConnection->method('connect')->willReturnCallback(static function () use (&$connected) {
            $connected = true;
        });

        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpChannel->method('getConnection')->willReturn($amqpConnection);
        $amqpChannel->method('isConnected')->willReturnCallback(static function () use (&$connected) {
            return $connected;
        });

        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->once())->method('publish');

        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getDeliveryTag')->willReturn(1);

        $queue = $this->createMock(\AMQPQueue::class);
        $queue->expects($this->once())->method('get')->willReturn($amqpEnvelope);
        $queue->expects($this->once())->method('ack')->with(1);

        $queueAfterReconnect = $this->createMock(\AMQPQueue::class);
        $queueAfterReconnect->expects($this->never())->method('ack');

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);
        $factory->method('createExchange')->willReturn($amqpExchange);
        $factory->method('createQueue')->willReturnOnConsecutiveCalls($queue, $queueAfterReconnect);

        $connection = Connection::fromDsn('amqp://localhost?heartbeat=1', [], $factory);

        $envelope = $connection->get(self::DEFAULT_EXCHANGE_NAME);

        (new \ReflectionProperty($connection, 'lastActivityTime'))->setValue($connection, time() - 3);

        $connection->publish('body');
        $connection->ack($envelope, self::DEFAULT_EXCHANGE_NAME);
    }

    public function testItReconnectsWhenHeartbeatExpiresAfterGettingNoMessage()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createMock(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $connected = true;

        $amqpConnection->expects($this->once())->method('disconnect')->willReturnCallback(static function () use (&$connected) {
            $connected = false;
        });
        $amqpConnection->method('connect')->willReturnCallback(static function () use (&$connected) {
            $connected = true;
        });

        $amqpChannel->method('getConnection')->willReturn($amqpConnection);
        $amqpChannel->method('isConnected')->willReturnCallback(static function () use (&$connected) {
            return $connected;
        });

        $amqpQueue->method('get')->willReturn(null);

        $connection = Connection::fromDsn('amqp://localhost?heartbeat=1', [], $factory);

        $this->assertNull($connection->get(self::DEFAULT_EXCHANGE_NAME));
        $this->assertNull($connection->get(self::DEFAULT_EXCHANGE_NAME));

        (new \ReflectionProperty($connection, 'lastActivityTime'))->setValue($connection, time() - 3);

        $connection->get(self::DEFAULT_EXCHANGE_NAME);
    }

    #[TestWith(['amqp://localhost', false, 'connect', 'disconnect'])]
    #[TestWith(['amqp://localhost?prefetch_count=3', true, 'connect', 'disconnect'])]
    #[TestWith(['amqp://localhost?prefetch_count=3&confirm_timeout=1', false, 'connect', 'disconnect'])]
    #[TestWith(['amqp://localhost?persistent=true', false, 'pconnect', null])]
    #[TestWith(['amqp://localhost?persistent=true&prefetch_count=3', false, 'pconnect', null])]
    #[TestWith(['amqp://localhost?persistent=true&prefetch_count=3&confirm_timeout=1', false, 'pconnect', null])]
    #[TestWith(['amqp://localhost?persistent=true&prefetch_count=3', true, 'pconnect', 'pdisconnect'])]
    #[TestWith(['amqp://localhost?persistent=true&prefetch_count=3&confirm_timeout=1', true, 'pconnect', 'pdisconnect'])]
    public function testCloseKeepsOnlyPersistentConnectionsThatDidNotConsume(string $dsn, bool $consume, string $connectMethod, ?string $disconnectMethod)
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createMock(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $this->createStub(\AMQPQueue::class),
            $this->createStub(\AMQPExchange::class)
        );

        $amqpChannel->method('getConnection')->willReturn($amqpConnection);
        $amqpChannel->method('isConnected')->willReturn(true);
        $amqpConnection->expects($this->exactly(2))->method($connectMethod);
        $amqpConnection->method('isPersistent')->willReturn('pconnect' === $connectMethod);
        $amqpConnection->expects('disconnect' === $disconnectMethod ? $this->once() : $this->never())->method('disconnect');
        $amqpConnection->expects('pdisconnect' === $disconnectMethod ? $this->once() : $this->never())->method('pdisconnect');

        $connection = Connection::fromDsn($dsn, [], $factory);
        $connection->close();
        $consume ? $connection->consume(['messages'], 1) : $connection->publish('body');
        $connection->close();
        $connection->channel();
    }

    public function testAConsumingConnectionWaitsForConfirmsOnAConnectionOfItsOwn()
    {
        $consumeConnection = $this->createMock(\AMQPConnection::class);
        $publishConnection = $this->createMock(\AMQPConnection::class);
        $consumeChannel = $this->createMock(\AMQPChannel::class);
        $publishChannel = $this->createMock(\AMQPChannel::class);
        $consumeExchange = $this->createMock(\AMQPExchange::class);
        $publishExchange = $this->createMock(\AMQPExchange::class);
        $amqpQueue = $this->createStub(\AMQPQueue::class);

        $factory = $this->createMock(AmqpFactory::class);
        $factory->expects($this->exactly(2))->method('createConnection')->willReturn($consumeConnection, $publishConnection);
        $factory->method('createChannel')->willReturnCallback(static fn (\AMQPConnection $connection) => $connection === $consumeConnection ? $consumeChannel : $publishChannel);
        $factory->method('createQueue')->willReturn($amqpQueue);
        $factory->expects($this->exactly(2))->method('createExchange')->willReturnCallback(static fn (\AMQPChannel $channel) => $channel === $consumeChannel ? $consumeExchange : $publishExchange);

        $consumeConnection->expects($this->once())->method('pconnect');
        $consumeConnection->method('isPersistent')->willReturn(true);
        $consumeConnection->expects($this->once())->method('pdisconnect');
        $publishConnection->expects($this->once())->method('connect');
        $publishConnection->expects($this->once())->method('disconnect');

        $consumeChannel->method('isConnected')->willReturn(true);
        $consumeChannel->method('getConnection')->willReturn($consumeConnection);
        $consumeChannel->expects($this->once())->method('setPrefetchCount')->with(3);
        $consumeChannel->expects($this->once())->method('confirmSelect');
        $consumeChannel->expects($this->once())->method('waitForConfirm')->with(0.5);
        $publishChannel->method('isConnected')->willReturn(true);
        $publishChannel->method('getConnection')->willReturn($publishConnection);
        $publishChannel->expects($this->once())->method('confirmSelect');
        $publishChannel->expects($this->once())->method('waitForConfirm')->with(0.5);

        $amqpQueue->method('getName')->willReturn('messages');
        $amqpQueue->method('consume')->willReturnCallback(static function (?callable $callback) use ($amqpQueue) {
            if ($callback) {
                $callback(new \AMQPEnvelope(), $amqpQueue);
            }
        });
        $consumeExchange->expects($this->once())->method('declareExchange');
        $consumeExchange->expects($this->once())->method('publish')->with('before');
        $publishExchange->expects($this->once())->method('publish')->with('after');

        $connection = Connection::fromDsn('amqp://localhost?prefetch_count=3&confirm_timeout=0.5&persistent=true', [], $factory);
        $connection->publish('before');
        $this->assertCount(1, $connection->consume(['messages'], 1));
        $connection->publish('after');
        $connection->close();
    }

    public function testAConsumingConnectionThatDoesNotWaitForConfirmsPublishesOnItsOwnChannel()
    {
        $amqpChannel = $this->createStub(\AMQPChannel::class);
        $amqpChannel->method('isConnected')->willReturn(true);
        $amqpQueue = $this->createStub(\AMQPQueue::class);
        $amqpQueue->method('getName')->willReturn('messages');
        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->once())->method('publish')->with('body');

        $factory = $this->createMock(AmqpFactory::class);
        $factory->expects($this->once())->method('createConnection')->willReturn($this->createStub(\AMQPConnection::class));
        $factory->method('createChannel')->willReturn($amqpChannel);
        $factory->method('createQueue')->willReturn($amqpQueue);
        $factory->method('createExchange')->willReturn($amqpExchange);

        $connection = Connection::fromDsn('amqp://localhost?prefetch_count=3', [], $factory);
        $connection->consume(['messages'], 1);
        $connection->publish('body');
    }

    public function testAPublishRetriedOnAConsumingConnectionKeepsItsConsumeChannel()
    {
        $consumeConnection = $this->createStub(\AMQPConnection::class);
        $consumeChannel = $this->createStub(\AMQPChannel::class);
        $consumeChannel->method('isConnected')->willReturn(true);
        $publishChannel = $this->createStub(\AMQPChannel::class);
        $publishChannel->method('isConnected')->willReturn(true);
        $amqpQueue = $this->createStub(\AMQPQueue::class);
        $amqpQueue->method('getName')->willReturn('messages');
        $amqpExchange = $this->createMock(\AMQPExchange::class);

        $factory = $this->createMock(AmqpFactory::class);
        // the consume connection, then one publish connection per attempt
        $factory->expects($this->exactly(3))->method('createConnection')->willReturn($consumeConnection, $this->createStub(\AMQPConnection::class), $this->createStub(\AMQPConnection::class));
        $factory->method('createChannel')->willReturnCallback(static fn (\AMQPConnection $connection) => $connection === $consumeConnection ? $consumeChannel : $publishChannel);
        $factory->method('createQueue')->willReturn($amqpQueue);
        $factory->method('createExchange')->willReturn($amqpExchange);

        $amqpExchange->expects($this->exactly(2))->method('publish')->willReturnOnConsecutiveCalls($this->throwException(new \AMQPConnectionException('a socket error occurred')), null);

        $connection = Connection::fromDsn('amqp://localhost?prefetch_count=3&confirm_timeout=0.5', [], $factory);
        $connection->consume(['messages'], 1);
        $connection->publish('body');

        $this->assertSame($consumeChannel, $connection->channel());
    }

    public function testClearResetsInFlightMessagesCounter()
    {
        $factory = $this->createStub(AmqpFactory::class);
        $connection = Connection::fromDsn('amqp://localhost', [], $factory);

        $reflection = new \ReflectionClass($connection);

        $inFlightMessagesProperty = $reflection->getProperty('inFlightMessages');
        $inFlightMessagesProperty->setValue($connection, 2);

        $clearMethod = $reflection->getMethod('clear');
        $clearMethod->invoke($connection);

        $this->assertSame(0, $inFlightMessagesProperty->getValue($connection));
    }

    public function testItWillRetryMaxThreeTimesWhenAMQPConnectionExceptionIsThrown()
    {
        $factory = new TestAmqpFactory(
            $amqpConnection = $this->createStub(\AMQPConnection::class),
            $amqpChannel = $this->createStub(\AMQPChannel::class),
            $amqpQueue = $this->createStub(\AMQPQueue::class),
            $amqpExchange = $this->createMock(\AMQPExchange::class)
        );

        $exception = new \AMQPConnectionException('a socket error occurred');

        $amqpExchange->expects($this->exactly(4))
            ->method('publish')
            ->willReturnOnConsecutiveCalls(
                $this->throwException($exception),
                $this->throwException($exception),
                $this->throwException($exception),
                $this->throwException($exception),
            );

        self::expectException($exception::class);
        self::expectExceptionMessage($exception->getMessage());

        $connection = Connection::fromDsn('amqp://localhost', [], $factory);
        $connection->publish('body');
    }

    private function createConfirmingConnection(array $confirms, array $connected = [true, true]): Connection
    {
        $callbacks = [];
        $amqpChannel = $this->createMock(\AMQPChannel::class);
        $amqpChannel->method('isConnected')->willReturnOnConsecutiveCalls(...$connected);
        $amqpChannel->method('setConfirmCallback')->willReturnCallback(static function (callable $ack, callable $nack) use (&$callbacks) {
            $callbacks = ['ack' => $ack, 'nack' => $nack];
        });
        $amqpChannel->expects($this->exactly(\count($confirms)))->method('waitForConfirm')->with(0.5)->willReturnCallback(static function () use (&$callbacks, &$confirms) {
            foreach (array_shift($confirms) as [$method, $seqNo]) {
                if (false === $callbacks[$method]($seqNo, false, false)) {
                    return;
                }
            }

            throw new \AMQPQueueException('Wait timeout exceed');
        });

        $factory = new TestAmqpFactory($this->createStub(\AMQPConnection::class), $amqpChannel, $this->createStub(\AMQPQueue::class), $this->createStub(\AMQPExchange::class));

        return Connection::fromDsn('amqp://localhost?confirm_timeout=0.5', [], $factory);
    }

    private function createConfirmingChannel(array $waits): \AMQPChannel
    {
        $callbacks = [];
        $amqpChannel = $this->createMock(\AMQPChannel::class);
        $amqpChannel->method('isConnected')->willReturn(true);
        $amqpChannel->method('setConfirmCallback')->willReturnCallback(static function (?callable $ack, ?callable $nack) use (&$callbacks) {
            $callbacks = ['ack' => $ack, 'nack' => $nack];
        });
        $amqpChannel->expects($this->exactly(\count($waits)))->method('waitForConfirm')->with(0.5)->willReturnCallback(static function () use (&$waits, &$callbacks) {
            foreach (array_shift($waits) as $confirm) {
                if ($confirm instanceof \Throwable) {
                    throw $confirm;
                }

                [$method, $tag, $multiple] = $confirm;

                if (false === ('ack' === $method ? $callbacks['ack']($tag, $multiple) : $callbacks['nack']($tag, $multiple, false))) {
                    return;
                }
            }
        });

        return $amqpChannel;
    }

    private function createDelayOrRetryConnection(\AMQPExchange $delayExchange, string $deadLetterExchangeName, string $delayQueueName, bool|string $dailyDelayQueues = false, int $expectedDelay = 5000, array $delayOptions = []): Connection
    {
        $amqpConnection = $this->createStub(\AMQPConnection::class);
        $amqpChannel = $this->createStub(\AMQPChannel::class);

        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createConnection')->willReturn($amqpConnection);
        $factory->method('createChannel')->willReturn($amqpChannel);

        $delayQueue = $this->createMock(\AMQPQueue::class);
        $factory->method('createQueue')->willReturn($this->createStub(\AMQPQueue::class), $delayQueue);
        $factory->method('createExchange')->willReturn($this->createStub(\AMQPExchange::class), $delayExchange);
        $baseExpire = filter_var($dailyDelayQueues, \FILTER_VALIDATE_BOOL) ? 86400 * 1000 : 0;
        $delayQueue->expects($this->once())->method('setName')->with($delayQueueName);
        $delayQueue->expects($this->once())->method('setArguments')->with([
            'x-message-ttl' => $expectedDelay,
            'x-expires' => $expectedDelay + 10000 + $baseExpire,
            'x-dead-letter-exchange' => $deadLetterExchangeName,
            'x-dead-letter-routing-key' => '',
        ]);

        $delayQueue->expects($this->once())->method('declareQueue');
        $delayQueue->expects($this->once())->method('bind')->with('delays', $delayQueueName);
        if (false !== $dailyDelayQueues) {
            $delayOptions['daily_delay_queues'] = $dailyDelayQueues;
        }

        return Connection::fromDsn('amqp://localhost', $delayOptions ? ['delay' => $delayOptions] : [], $factory);
    }

    public function testGettingDefaultExchange()
    {
        $factory = $this->createMock(AmqpFactory::class);

        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->once())->method('setName')->with('');
        $amqpExchange->expects($this->once())->method('setType')->with(\AMQP_EX_TYPE_DIRECT);
        $amqpExchange->expects($this->never())->method('setFlags');
        $amqpExchange->expects($this->never())->method('setArguments');

        $factory->expects($this->once())->method('createExchange')->willReturn($amqpExchange);

        $connection = new Connection([
            'host' => 'localhost',
            'port' => 5672,
            'vhost' => '/',
        ], [
            'name' => '',
        ], [
            '' => [],
        ], $factory);

        $connection->exchange();
    }

    public function testBindIsNotCalledWhenPublishingInDefaultExchange()
    {
        $factory = $this->createMock(AmqpFactory::class);

        $amqpExchange = $this->createMock(\AMQPExchange::class);
        $amqpExchange->expects($this->never())->method('declareExchange');

        $factory->expects($this->once())->method('createExchange')->willReturn($amqpExchange);
        $factory->expects($this->once())->method('createQueue')->willReturn($queue = $this->createMock(\AMQPQueue::class));
        $queue->expects($this->never())->method('bind');

        $connection = new Connection([
            'host' => 'localhost',
            'port' => 5672,
            'vhost' => '/',
        ], [
            'name' => '',
        ], [
            '' => [],
        ], $factory);

        $connection->publish('body');
    }

    public function testDefaultQueueBindingCanBeDisabledViaQueuesOption()
    {
        $this->assertEquals(
            new Connection(
                connectionOptions: [
                    'host' => 'localhost',
                    'port' => 5672,
                    'vhost' => '/',
                ],
                exchangeOptions: [
                    'name' => self::DEFAULT_EXCHANGE_NAME,
                ],
                queuesOptions: []
            ),
            Connection::fromDsn('amqp://', ['queues' => false])
        );
    }

    public function testDefaultQueueBindingCanBeDisabledViaDsnQueuesOption()
    {
        $this->assertEquals(
            new Connection(
                connectionOptions: [
                    'host' => 'localhost',
                    'port' => 5672,
                    'vhost' => '/',
                ],
                exchangeOptions: [
                    'name' => self::DEFAULT_EXCHANGE_NAME,
                ],
                queuesOptions: []
            ),
            Connection::fromDsn('amqp://localhost?queues=false')
        );
    }
}

class TestAmqpFactory extends AmqpFactory
{
    public function __construct(
        private \AMQPConnection $connection,
        private \AMQPChannel $channel,
        private \AMQPQueue $queue,
        private \AMQPExchange $exchange,
    ) {
    }

    public function createConnection(array $credentials): \AMQPConnection
    {
        return $this->connection;
    }

    public function createChannel(\AMQPConnection $connection): \AMQPChannel
    {
        return $this->channel;
    }

    public function createQueue(\AMQPChannel $channel): \AMQPQueue
    {
        return $this->queue;
    }

    public function createExchange(\AMQPChannel $channel): \AMQPExchange
    {
        return $this->exchange;
    }
}
