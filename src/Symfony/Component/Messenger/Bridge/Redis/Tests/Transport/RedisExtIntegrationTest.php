<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Redis\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Relay\Relay;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Redis\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisReceivedStamp;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisReceiver;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Worker;

#[RequiresPhpExtension('redis')]
#[Group('time-sensitive')]
#[Group('integration')]
class RedisExtIntegrationTest extends TestCase
{
    private \Redis|Relay|null $redis = null;
    private ?Connection $connection = null;

    protected function setUp(): void
    {
        if (!getenv('MESSENGER_REDIS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_REDIS_DSN" environment variable is required.');
        }

        try {
            $this->redis = $this->createRedisClient();
            $this->connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), [], $this->redis);
            $this->connection->cleanup();
            $this->connection->setup();
        } catch (\Exception $e) {
            self::markTestSkipped($e->getMessage());
        }
    }

    public function testConnectionSendAndGet()
    {
        $this->connection->add('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => '{"message": "Hi"}',
                'headers' => ['type' => DummyMessage::class],
            ]),
        ], $message[0]['data']);
    }

    public function testGetTheFirstAvailableMessage()
    {
        $this->connection->add('{"message": "Hi1"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "Hi2"}', ['type' => DummyMessage::class]);
        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => '{"message": "Hi1"}',
                'headers' => ['type' => DummyMessage::class],
            ]),
        ], $message[0]['data']);
        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => '{"message": "Hi2"}',
                'headers' => ['type' => DummyMessage::class],
            ]),
        ], $message[0]['data']);
    }

    public function testConnectionSendWithSameContent()
    {
        $body = '{"message": "Hi"}';
        $headers = ['type' => DummyMessage::class];

        $this->connection->add($body, $headers);
        $this->connection->add($body, $headers);

        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => $body,
                'headers' => $headers,
            ]),
        ], $message[0]['data']);

        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => $body,
                'headers' => $headers,
            ]),
        ], $message[0]['data']);
    }

    public function testConnectionSendAndGetDelayed()
    {
        $this->connection->add('{"message": "Hi"}', ['type' => DummyMessage::class], 500);
        $message = $this->connection->get();
        $this->assertNull($message);
        sleep(2);
        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => '{"message": "Hi"}',
                'headers' => ['type' => DummyMessage::class],
            ]),
        ], $message[0]['data']);
    }

    public function testConnectionSendDelayedMessagesWithSameContent()
    {
        $body = '{"message": "Hi"}';
        $headers = ['type' => DummyMessage::class];

        $this->connection->add($body, $headers, 500);
        $this->connection->add($body, $headers, 500);
        sleep(2);
        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => $body,
                'headers' => $headers,
            ]),
        ], $message[0]['data']);

        $message = $this->connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => $body,
                'headers' => $headers,
            ]),
        ], $message[0]['data']);
    }

    public function testDelayedMessageIsNotLostWhenAddingItToTheStreamFails()
    {
        $body = '{"message": "Hi"}';
        $headers = ['type' => DummyMessage::class];
        $stream = $this->getConnectionStream($this->connection);

        $this->connection->add($body, $headers, 500);
        sleep(2);

        // make XADD fail by exhausting the stream IDs, reading the stream still works
        $this->redis->rawCommand('XSETID', $stream, '18446744073709551615-18446744073709551615');

        try {
            $this->connection->get();
            $this->fail('Adding the message to the stream should have failed.');
        } catch (TransportException) {
        }

        $this->redis->del($stream);
        $this->connection->setup();

        $message = $this->connection->get();
        $this->assertNotNull($message, 'The delayed message has been lost.');
        $this->assertSame(['message' => json_encode(['body' => $body, 'headers' => $headers])], $message[0]['data']);
    }

    public function testStreamIsConsumedWhenAddingDelayedMessagesToItFails()
    {
        $body = '{"message": "Hi"}';
        $delayedBody = '{"message": "Delayed"}';
        $headers = ['type' => DummyMessage::class];
        $stream = $this->getConnectionStream($this->connection);

        $this->connection->add($delayedBody, $headers, 500);
        $this->connection->add($body, $headers);
        sleep(2);

        $this->redis->rawCommand('XSETID', $stream, '18446744073709551615-18446744073709551615');

        $message = $this->connection->get();
        $this->assertNotNull($message, 'The message already in the stream should have been consumed.');
        $this->assertSame(['message' => json_encode(['body' => $body, 'headers' => $headers])], $message[0]['data']);

        try {
            $this->connection->get();
            $this->fail('Adding the delayed message to the stream should have failed.');
        } catch (TransportException) {
        }

        $this->assertSame(1, $this->redis->zCard($stream.'__queue'), 'The delayed message should still be in the sorted set.');

        $this->redis->del($stream);
        $this->connection->setup();

        $message = $this->connection->get();
        $this->assertNotNull($message, 'The delayed message has been lost.');
        $this->assertSame(['message' => json_encode(['body' => $delayedBody, 'headers' => $headers])], $message[0]['data']);
    }

    public function testAbandonedDelayedMessageIsRetriedAfterRedeliverTimeout()
    {
        $body = '{"message": "Hi"}';
        $headers = ['type' => DummyMessage::class];

        $this->connection->add($body, $headers, 500);
        sleep(2);

        $redis = $this->getMockBuilder($this->redis::class)->onlyMethods(['xadd', 'rawCommand'])->getMock();
        $connectionLost = false;
        $redis->expects($this->once())->method('xadd')->willReturnCallback(static function () use (&$connectionLost) {
            $connectionLost = true;

            throw new \RedisException('Connection lost');
        });
        $redis->method('rawCommand')->willReturnCallback(function (...$args) use (&$connectionLost) {
            if ($connectionLost) {
                throw new \RedisException('Connection lost');
            }

            return $this->redis->rawCommand(...$args);
        });
        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), ['redeliver_timeout' => 1], $redis);

        try {
            $connection->get();
            $this->fail('Adding the message to the stream should have failed.');
        } catch (TransportException) {
        }

        $this->assertNull($this->connection->get(), 'The message should not be available before redeliver_timeout.');

        sleep(2);

        $message = $this->connection->get();
        $this->assertNotNull($message, 'The delayed message has been lost.');
        $this->assertSame(['message' => json_encode(['body' => $body, 'headers' => $headers])], $message[0]['data']);
    }

    public function testDelayedMessageIsNotMovedTwiceWithZeroRedeliverTimeout()
    {
        $this->connection->add('{"message": "Hi"}', ['type' => DummyMessage::class], 500);
        sleep(2);

        $redis = $this->getMockBuilder($this->redis::class)->onlyMethods(['xadd'])->getMock();
        $redis->expects($this->once())->method('xadd')->willReturnCallback(function ($key, $id, $values) {
            $this->connection->get();

            return $this->redis->xadd($key, $id, $values);
        });
        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), ['redeliver_timeout' => 0], $redis);

        $connection->get();

        $this->assertSame(1, $this->redis->xLen($this->getConnectionStream($this->connection)));
    }

    public function testMalformedDelayedMessageDoesNotBlockTheTransport()
    {
        $headers = ['type' => DummyMessage::class];
        $this->connection->add('{"message": "Hi"}', $headers);
        $this->redis->rawCommand('ZADD', $this->getConnectionStream($this->connection).'__queue', '0', 'not json');

        $message = $this->connection->get();
        $this->assertSame(['message' => json_encode(['body' => '{"message": "Hi"}', 'headers' => $headers])], $message[0]['data']);

        $message = $this->connection->get();
        $this->assertSame(['message' => json_encode(['body' => 'not json', 'headers' => []])], $message[0]['data']);
    }

    public function testConnectionBelowRedeliverTimeout()
    {
        // lower redeliver timeout and claim interval
        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), [], $this->redis);

        $connection->cleanup();
        $connection->setup();

        $body = '{"message": "Hi"}';
        $headers = ['type' => DummyMessage::class];

        // Add two messages
        $connection->add($body, $headers);

        // Read first message with other consumer
        $this->redis->xreadgroup(
            $this->getConnectionGroup($connection),
            'other-consumer2',
            [$this->getConnectionStream($connection) => '>'],
            1
        );

        // Queue will not have any messages yet
        $this->assertNull($connection->get());
    }

    public function testConnectionClaimAndRedeliver()
    {
        // lower redeliver timeout and claim interval
        $connection = Connection::fromDsn(
            getenv('MESSENGER_REDIS_DSN'),
            ['redeliver_timeout' => 0, 'claim_interval' => 500],

            $this->redis
        );

        $connection->cleanup();
        $connection->setup();

        $body1 = '{"message": "Hi"}';
        $body2 = '{"message": "Bye"}';
        $headers = ['type' => DummyMessage::class];

        // Add two messages
        $connection->add($body1, $headers);
        $connection->add($body2, $headers);

        // Read first message with other consumer
        $this->redis->xreadgroup(
            $this->getConnectionGroup($connection),
            'other-consumer2',
            [$this->getConnectionStream($connection) => '>'],
            1
        );

        // Queue will return the pending message first because redeliver_timeout = 0
        $message = $connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => $body1,
                'headers' => $headers,
            ]),
        ], $message[0]['data']);
        $connection->ack($message[0]['id']);

        // Queue will return the second message
        $message = $connection->get();
        $this->assertEquals([
            'message' => json_encode([
                'body' => $body2,
                'headers' => $headers,
            ]),
        ], $message[0]['data']);
        $connection->ack($message[0]['id']);
    }

    #[DataProvider('sentinelOptionNames')]
    public function testSentinel(string $sentinelOptionName)
    {
        if (!$hosts = getenv('REDIS_SENTINEL_HOSTS')) {
            $this->markTestSkipped('REDIS_SENTINEL_HOSTS env var is not defined.');
        }

        if (!getenv('MESSENGER_REDIS_SENTINEL_MASTER')) {
            $this->markTestSkipped('MESSENGER_REDIS_SENTINEL_MASTER env var is not defined.');
        }

        $dsn = 'redis:?host['.str_replace(' ', ']&host[', $hosts).']';

        $connection = Connection::fromDsn($dsn,
            ['delete_after_ack' => true,
                $sentinelOptionName => getenv('MESSENGER_REDIS_SENTINEL_MASTER') ?: null,
            ], $this->redis);

        $connection->add('1', []);
        $this->assertNotEmpty($message = $connection->get());
        $this->assertSame([
            'message' => json_encode([
                'body' => '1',
                'headers' => [],
            ]),
        ], $message[0]['data']);
        $connection->reject($message[0]['id']);
        $connection->cleanup();
    }

    public static function sentinelOptionNames(): \Generator
    {
        yield ['sentinel'];
        yield ['redis_sentinel'];
        yield ['sentinel_master'];
    }

    public function testLazySentinel()
    {
        if (!$hosts = getenv('REDIS_SENTINEL_HOSTS')) {
            $this->markTestSkipped('REDIS_SENTINEL_HOSTS env var is not defined.');
        }

        if (!getenv('MESSENGER_REDIS_SENTINEL_MASTER')) {
            $this->markTestSkipped('MESSENGER_REDIS_SENTINEL_MASTER env var is not defined.');
        }

        $dsn = 'redis:?host['.str_replace(' ', ']&host[', $hosts).']';

        $connection = Connection::fromDsn($dsn,
            ['lazy' => true,
                'delete_after_ack' => true,
                'sentinel' => getenv('MESSENGER_REDIS_SENTINEL_MASTER') ?: null,
            ], $this->redis);

        $connection->add('1', []);
        $this->assertNotEmpty($message = $connection->get());
        $this->assertSame([
            'message' => json_encode([
                'body' => '1',
                'headers' => [],
            ]),
        ], $message[0]['data']);
        $connection->reject($message[0]['id']);
        $connection->cleanup();
    }

    public function testLazyCluster()
    {
        $this->skipIfRedisClusterUnavailable();

        $connection = new Connection(['lazy' => true, 'host' => explode(' ', getenv('REDIS_CLUSTER_HOSTS'))]);

        $connection->add('1', []);
        $this->assertNotEmpty($message = $connection->get());
        $this->assertSame([
            'message' => json_encode([
                'body' => '1',
                'headers' => [],
            ]),
        ], $message[0]['data']);
        $connection->reject($message[0]['id']);
        $connection->cleanup();
    }

    public function testDelayedMessageWithCluster()
    {
        $this->skipIfRedisClusterUnavailable();

        $connection = new Connection(['host' => explode(' ', getenv('REDIS_CLUSTER_HOSTS'))]);
        $connection->cleanup();

        try {
            $connection->add('1', [], 500);
            $this->assertNull($connection->get());
            sleep(2);
            $this->assertNotEmpty($message = $connection->get());
            $this->assertSame([
                'message' => json_encode([
                    'body' => '1',
                    'headers' => [],
                ]),
            ], $message[0]['data']);
            $connection->ack($message[0]['id']);
        } finally {
            $connection->cleanup();
        }
    }

    public function testLazy()
    {
        $redis = $this->createRedisClient();
        $connection = Connection::fromDsn('redis://localhost/messenger-lazy?lazy=1', [], $redis);

        $connection->add('1', []);

        try {
            $this->assertNotEmpty($message = $connection->get());
            $this->assertSame([
                'message' => json_encode([
                    'body' => '1',
                    'headers' => [],
                ]),
            ], $message[0]['data']);
            $connection->reject($message[0]['id']);
        } finally {
            $redis->unlink('messenger-lazy');
        }
    }

    public function testDbIndex()
    {
        $redis = $this->createRedisClient();

        Connection::fromDsn('redis://localhost/queue?dbindex=2', [], $redis);

        $this->assertSame(2, $redis->getDbNum());
    }

    public function testPersistentConnectionSelectsTheDefaultDatabase()
    {
        $persistentId = uniqid('messenger');

        Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), ['persistent_id' => $persistentId, 'dbindex' => 2])->close();

        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), ['persistent_id' => $persistentId]);

        try {
            $connection->add('{"message": "Hi"}', ['type' => DummyMessage::class]);

            $this->assertNotNull($this->connection->get(), 'The message was not added to the default database.');
        } finally {
            $connection->cleanup();
        }
    }

    public function testFromDsnWithMultipleHosts()
    {
        $this->skipIfRedisClusterUnavailable();

        $hosts = explode(' ', getenv('REDIS_CLUSTER_HOSTS'));

        $dsn = array_map(static fn ($host) => 'redis://'.$host, $hosts);
        $dsn = implode(',', $dsn);

        $this->assertInstanceOf(Connection::class, Connection::fromDsn($dsn, []));
    }

    public function testJsonError()
    {
        $redis = $this->createRedisClient();
        $connection = Connection::fromDsn('redis://localhost/messenger-json-error', [], $redis);
        try {
            $connection->add("\xB1\x31", []);

            $this->fail('Expected exception to be thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Malformed UTF-8 characters, possibly incorrectly encoded', $e->getMessage());
        } finally {
            $redis->unlink('messenger-json-error');
        }
    }

    #[Group('transient-on-windows')]
    public function testGetNonBlocking()
    {
        $redis = $this->createRedisClient();

        $connection = Connection::fromDsn('redis://localhost/messenger-getnonblocking', ['sentinel' => null], $redis);

        try {
            $this->assertNull($connection->get()); // no message, should return null immediately
            $connection->add('1', []);
            $this->assertNotEmpty($message = $connection->get());
            $connection->reject($message[0]['id']);
        } finally {
            $redis->unlink('messenger-getnonblocking');
        }
    }

    #[Group('transient-on-windows')]
    public function testGetAfterReject()
    {
        $redis = $this->createRedisClient();
        $connection = Connection::fromDsn('redis://localhost/messenger-rejectthenget', ['sentinel' => null], $redis);

        try {
            $connection->add('1', []);
            $connection->add('2', []);

            $failing = $connection->get();
            $connection->reject($failing[0]['id']);

            $connection = Connection::fromDsn('redis://localhost/messenger-rejectthenget', ['sentinel' => null], $redis);
            $this->assertNotNull($connection->get());
        } finally {
            $redis->unlink('messenger-rejectthenget');
        }
    }

    #[Group('transient-on-windows')]
    public function testItProperlyHandlesEmptyMessages()
    {
        $redisReceiver = new RedisReceiver($this->connection, new Serializer());

        $this->connection->add('{"message": "Hi1"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "Hi2"}', ['type' => DummyMessage::class]);

        $redisReceiver->get();
        $this->redis->xtrim('messages', 1);

        // The consumer died during handling a message while performing xtrim in parallel process
        $this->redis = new \Redis();
        $this->connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), ['delete_after_ack' => true], $this->redis);
        $redisReceiver = new RedisReceiver($this->connection, new Serializer());

        /** @var Envelope[] $envelope */
        $envelope = $redisReceiver->get();
        $this->assertCount(1, $envelope);

        $message = $envelope[0]->getMessage();
        $this->assertInstanceOf(DummyMessage::class, $message);
        $this->assertEquals('Hi2', $message->getMessage());
    }

    public function testItConsumesEntriesAddedWithARawXadd()
    {
        $this->redis->xAdd('messages', '*', [
            'body' => '{"message": "Hi"}',
            'headers' => json_encode(['type' => DummyMessage::class]),
        ]);

        $receiver = new RedisReceiver($this->connection, new Serializer());
        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
    }

    public function testTheExtensionDoesNotUnserializeEntries()
    {
        $message = json_encode(['body' => '{"message": "Hi"}', 'headers' => ['type' => DummyMessage::class]]);
        $note = serialize(new \ArrayObject());
        $this->redis->rawCommand('XADD', 'messages', '*', 'message', $message, 'note', $note);

        $this->assertSame(['message' => $message, 'note' => $note], $this->connection->get()[0]['data']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testTheExtensionDoesNotUnserializeEntriesWhenThePhpSerializerIsConfigured()
    {
        $this->expectUserDeprecationMessage('Since symfony/redis-messenger 8.3: Setting the "serializer" option of the Redis Messenger transport to another value than 0 (\Redis::SERIALIZER_NONE) is deprecated and will throw in 9.0.');

        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), ['serializer' => \Redis::SERIALIZER_PHP]);
        $message = json_encode(['body' => '{"message": "Hi"}', 'headers' => ['type' => DummyMessage::class]]);
        $note = serialize(new \ArrayObject());
        $this->redis->rawCommand('XADD', 'messages', '*', 'message', $message, 'note', $note);

        $this->assertSame(['message' => $message, 'note' => $note], $connection->get()[0]['data']);
    }

    public function testItConsumesEntriesAddedWithThePhpSerializerOfTheExtension()
    {
        $this->redis->rawCommand('XADD', 'messages', '*', 'message', serialize(json_encode([
            'body' => '{"message": "Hi"}',
            'headers' => ['type' => DummyMessage::class],
        ])));

        $receiver = new RedisReceiver($this->connection, new Serializer());
        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());

        $id = $envelopes[0]->last(RedisReceivedStamp::class)->getId();
        $this->assertEquals(new DummyMessage('Hi'), $receiver->find($id)->getMessage());
        $this->assertCount(1, iterator_to_array($receiver->all()));
    }

    public function testItCountMessages()
    {
        $this->assertSame(0, $this->connection->getMessageCount());

        $this->connection->add('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "Hi"}', ['type' => DummyMessage::class]);

        $this->assertSame(3, $this->connection->getMessageCount());

        $message = $this->connection->get();
        $this->connection->ack($message[0]['id']);

        $this->assertSame(2, $this->connection->getMessageCount());

        $message = $this->connection->get();
        $this->connection->reject($message[0]['id']);

        $this->assertSame(1, $this->connection->getMessageCount());
    }

    public function testPendingMessagesAreNotReturnedAsDuplicatesBeforeAck()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "2"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "3"}', ['type' => DummyMessage::class]);

        // Fetch all 3 without acking — simulates a batch handler collecting messages.
        // The old code would return msg-1 three times because it always read from ID '0'.
        $msg1 = $this->connection->get();
        $msg2 = $this->connection->get();
        $msg3 = $this->connection->get();

        $this->assertNotNull($msg1);
        $this->assertNotNull($msg2);
        $this->assertNotNull($msg3);

        $ids = [$msg1[0]['id'], $msg2[0]['id'], $msg3[0]['id']];
        $this->assertCount(3, array_unique($ids), 'Each get() must return a distinct message, not duplicates');

        // After all pending are consumed, next get() must return null (no new messages)
        $this->assertNull($this->connection->get());

        $this->connection->ack($msg1[0]['id']);
        $this->connection->ack($msg2[0]['id']);
        $this->connection->ack($msg3[0]['id']);

        $this->assertNull($this->connection->get());
    }

    public function testSendBatch()
    {
        $redis = $this->createRedisClient();
        $connection = Connection::fromDsn('redis://localhost/messenger-batch', [], $redis);
        $connection->cleanup();
        $transport = new RedisTransport($connection, new Serializer());

        try {
            $sent = $transport->sendBatch([
                'a' => new Envelope(new DummyMessage('Hi1')),
                'b' => new Envelope(new DummyMessage('Hi2'), [new DelayStamp(60000)]),
                'c' => new Envelope(new DummyMessage('Hi3')),
            ]);

            $this->assertSame(['a', 'b', 'c'], array_keys($sent));

            $received = [...$transport->get(3)];

            $this->assertCount(2, $received);
            $this->assertEquals(new DummyMessage('Hi1'), $received[0]->getMessage());
            $this->assertSame($sent['a']->last(TransportMessageIdStamp::class)->getId(), $received[0]->last(RedisReceivedStamp::class)->getId());
            $this->assertEquals(new DummyMessage('Hi3'), $received[1]->getMessage());
            $this->assertSame($sent['c']->last(TransportMessageIdStamp::class)->getId(), $received[1]->last(RedisReceivedStamp::class)->getId());

            $delayed = $redis->rawCommand('ZRANGE', 'messenger-batch__queue', '0', '-1');

            $this->assertCount(1, $delayed);
            $this->assertSame($sent['b']->last(TransportMessageIdStamp::class)->getId(), json_decode($delayed[0], true)['uniqid']);
        } finally {
            $redis->unlink('messenger-batch', 'messenger-batch__queue');
        }
    }

    public function testSendBatchTellsWhichMessagesWereSent()
    {
        $redis = $this->createRedisClient();
        $connection = Connection::fromDsn('redis://localhost/messenger-batch', [], $redis);
        $connection->cleanup();
        $transport = new RedisTransport($connection, new Serializer());
        $redis->set('messenger-batch__queue', 'not a sorted set');

        try {
            $transport->sendBatch([
                'a' => new Envelope(new DummyMessage('Hi1')),
                'b' => new Envelope(new DummyMessage('Hi2'), [new DelayStamp(60000)]),
                'c' => new Envelope(new DummyMessage('Hi3')),
            ]);

            $this->fail('An exception should have been thrown.');
        } catch (BatchSendFailedException $e) {
            $this->assertSame(['a', 'c'], array_keys($e->getEnvelopes()));
            $this->assertSame(['b'], array_keys($e->getExceptions()));
            $this->assertInstanceOf(TransportException::class, $e->getExceptions()['b']);
            $this->assertSame(array_map(static fn (Envelope $envelope) => $envelope->last(TransportMessageIdStamp::class)->getId(), array_values($e->getEnvelopes())), array_column($connection->findAll(), 'id'));
        } finally {
            $redis->unlink('messenger-batch', 'messenger-batch__queue');
        }
    }

    public function testTheTransportConnectsAgainAfterBeingClosed()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'));
        $transport = new RedisTransport($connection, new Serializer());
        $transport->send(new Envelope(new DummyMessage('Hi')));
        $redis = \WeakReference::create((new \ReflectionProperty(Connection::class, 'redis'))->getValue($connection));

        $transport->close();
        $this->assertNull($redis->get());

        $received = [...$transport->get()];
        $this->assertCount(1, $received);
        $this->assertEquals(new DummyMessage('Hi'), $received[0]->getMessage());
    }

    public function testPendingMessagesAreReadAgainAfterClosing()
    {
        $transport = new RedisTransport($this->connection, new Serializer());

        $transport->send(new Envelope(new DummyMessage('Hi')));
        $transport->send(new Envelope(new DummyMessage('Bye')));

        $received = iterator_to_array($transport->get());
        $this->assertEquals(new DummyMessage('Hi'), $received[0]->getMessage());

        $transport->close();

        $received = iterator_to_array($transport->get());
        $this->assertEquals(new DummyMessage('Hi'), $received[0]->getMessage());
    }

    public function testReleasedMessageIsClaimedAtOnceByAnotherConsumer()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "2"}', ['type' => DummyMessage::class]);
        [$first, $second] = $this->connection->get(2);
        $this->connection->ack($first['id']);

        $this->assertNull($this->createConsumer('other')->get(), 'The message is hidden until it is released');

        $this->connection->release($second['id']);

        $other = $this->createConsumer('other');
        $message = $other->get();
        $this->assertSame($second['id'], $message[0]['id']);
        $this->assertSame($second['data'], $message[0]['data']);
        $this->assertSame([[$second['id'], $this->getConnectionConsumer($other)]], array_map(static fn (array $pending) => [$pending[0], $pending[1]], $this->redis->xpending($this->getConnectionStream($this->connection), $this->getConnectionGroup($this->connection), '-', '+', 10)));
    }

    public function testReleasedMessageIsDeliveredOnce()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];

        $this->connection->release($id);

        $this->assertSame($id, $this->createConsumer('1')->get()[0]['id']);
        $this->assertNull($this->createConsumer('2')->get());
        $this->assertNull($this->connection->get(), 'The released message is not read again from the pending list of the consumer that released it');
    }

    public function testReleasedMessageIsReadAgainByTheConsumerThatReleasedIt()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];

        $this->connection->release($id);

        $this->assertSame($id, $this->connection->get()[0]['id']);
        $this->assertNull($this->createConsumer('other')->get(), 'Another consumer does not claim a message that was delivered again');
    }

    public function testReleaseDoesNotUndoTheClaimOfAnotherConsumer()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];
        // after the redeliver timeout, another consumer claims the message
        $claiming = $this->createConsumer('claiming', redeliverTimeout: 0);
        $this->assertSame($id, $claiming->get()[0]['id']);

        $this->connection->release($id);

        $this->assertNull($this->createConsumer('other')->get());
        $pending = $this->redis->xpending($this->getConnectionStream($this->connection), $this->getConnectionGroup($this->connection), '-', '+', 10);
        $this->assertSame([$id, $this->getConnectionConsumer($claiming)], [$pending[0][0], $pending[0][1]]);
        $this->assertLessThan(60000, $pending[0][2]);
    }

    public function testALateKeepaliveDoesNotTakeBackAMessageThatAnotherConsumerClaimed()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];
        // after the redeliver timeout, another consumer claims the message
        $claiming = $this->createConsumer('claiming', redeliverTimeout: 0);
        $this->assertSame($id, $claiming->get()[0]['id']);

        $this->connection->keepalive($id);
        $this->connection->release($id);

        $pending = $this->redis->xpending($this->getConnectionStream($this->connection), $this->getConnectionGroup($this->connection), '-', '+', 10);
        $this->assertSame([$id, $this->getConnectionConsumer($claiming)], [$pending[0][0], $pending[0][1]]);
        $this->assertNull($this->createConsumer('other')->get());
    }

    public function testKeepaliveRenewsTheMessagesOfTheConsumer()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];
        $consumer = $this->getConnectionConsumer($this->connection);
        $this->redis->xclaim($this->getConnectionStream($this->connection), $this->getConnectionGroup($this->connection), $consumer, 0, [$id], ['IDLE' => 1000000, 'JUSTID']);

        $this->connection->keepalive($id);

        $pending = $this->redis->xpending($this->getConnectionStream($this->connection), $this->getConnectionGroup($this->connection), '-', '+', 10);
        $this->assertSame([$id, $consumer, 1], [$pending[0][0], $pending[0][1], $pending[0][3]]);
        $this->assertLessThan(60000, $pending[0][2]);
    }

    public function testAMessageThatWasKeptAliveIsReleasedToAnotherConsumer()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = $this->connection->get()[0]['id'];

        $this->connection->keepalive($id);
        $this->assertNull($this->createConsumer('other')->get(), 'The message is hidden while it is kept alive');

        $this->connection->release($id);

        $this->assertSame($id, $this->createConsumer('other')->get()[0]['id']);
    }

    public function testAReleasedMessageWaitsBehindAnOlderMessageThatIsStillHandled()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $this->connection->add('{"message": "2"}', ['type' => DummyMessage::class]);
        $busy = $this->createConsumer('busy');
        $older = $busy->get()[0]['id'];
        $released = $this->connection->get()[0]['id'];

        $this->connection->release($released);

        // a consumer looks only at the oldest pending message of the group, which is still handled
        $other = $this->createConsumer('other', claimInterval: 0);
        $this->assertNull($other->get());

        $busy->ack($older);

        $this->assertSame($released, $other->get()[0]['id']);
    }

    public function testReleaseIgnoresMessagesThatWereNotDeliveredByThisConnection()
    {
        $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
        $id = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), [], $this->createRedisClient())->get()[0]['id'];

        // same consumer name, but this connection did not deliver the message
        $this->connection->release($id);

        $this->assertNull($this->createConsumer('other')->get());
    }

    public function testAWorkerThatStopsInTheMiddleOfABatchLeavesTheRestToTheOtherConsumers()
    {
        $transport = new RedisTransport($this->connection, new Serializer());
        $ids = [];
        foreach (['first', 'second', 'third'] as $message) {
            $ids[] = $transport->send(new Envelope(new DummyMessage($message)))->last(TransportMessageIdStamp::class)->getId();
        }
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        (new Worker(['redis' => $transport], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);

        // the worker fetched the three messages, and released the two it did not handle: they look idle since the Unix epoch
        $pending = $this->redis->xpending($this->getConnectionStream($this->connection), $this->getConnectionGroup($this->connection), '-', '+', 10);
        $this->assertSame([[$ids[1], $this->getConnectionConsumer($this->connection), 1], [$ids[2], $this->getConnectionConsumer($this->connection), 1]], array_map(static fn (array $pending) => [$pending[0], $pending[1], $pending[3]], $pending));
        $this->assertGreaterThan(3600000, $pending[0][2], 'Idle for longer than the default redeliver timeout');
        $this->assertGreaterThan(3600000, $pending[1][2], 'Idle for longer than the default redeliver timeout');

        // a consumer looks for abandoned messages when its own pending list is empty, and claims the oldest pending message of the group
        $received = [];
        foreach (['1', '2', '3'] as $consumer) {
            $other = new RedisTransport($this->createConsumer($consumer), new Serializer());
            foreach ($other->get(3) as $envelope) {
                $received[] = $envelope->getMessage()->getMessage();
                $other->ack($envelope);
            }
        }
        $this->assertSame(['second', 'third'], $received);
    }

    public function testKeepaliveAndReleaseWorkWhenRedisReplicatesScriptsVerbatim()
    {
        // before 7.0, Redis can replicate a script instead of its effects, and then refuses a write after a nondeterministic command like XPENDING
        try {
            $config = $this->redis->config('GET', 'lua-replicate-commands');
        } catch (\Exception) {
            $config = false;
        }
        if (!\is_array($config)) {
            $this->markTestSkipped('The Redis server does not allow CONFIG GET.');
        }
        if (!$replicateCommands = $config['lua-replicate-commands'] ?? null) {
            $this->markTestSkipped('Redis 7.0 removed the "lua-replicate-commands" option.');
        }
        try {
            $changed = $this->redis->config('SET', 'lua-replicate-commands', 'no');
        } catch (\Exception) {
            $changed = false;
        }
        if (true !== $changed) {
            $this->markTestSkipped('The Redis server does not allow CONFIG SET.');
        }

        try {
            $this->connection->add('{"message": "1"}', ['type' => DummyMessage::class]);
            $id = $this->connection->get()[0]['id'];

            $this->connection->keepalive($id);
            $this->connection->release($id);

            $this->assertSame($id, $this->createConsumer('other')->get()[0]['id']);
        } finally {
            $this->assertTrue($this->redis->config('SET', 'lua-replicate-commands', $replicateCommands), 'The "lua-replicate-commands" option is restored.');
        }
    }

    /**
     * Creates a consumer of the same stream and group, named after the consumer of $this->connection so that the names cannot collide.
     */
    private function createConsumer(string $suffix, int $redeliverTimeout = 3600, int $claimInterval = 60000): Connection
    {
        // the consumer name in the path of the DSN and the options in its query win over the options: set the properties instead, also the defaults of $this->connection
        $this->setClaimOptions($this->connection, 3600, 60000);
        $connection = Connection::fromDsn(getenv('MESSENGER_REDIS_DSN'), [], $this->createRedisClient());
        (new \ReflectionProperty(Connection::class, 'consumer'))->setValue($connection, $this->getConnectionConsumer($this->connection).'-'.$suffix);
        $this->setClaimOptions($connection, $redeliverTimeout, $claimInterval);

        return $connection;
    }

    private function setClaimOptions(Connection $connection, int $redeliverTimeout, int $claimInterval): void
    {
        (new \ReflectionProperty(Connection::class, 'redeliverTimeout'))->setValue($connection, $redeliverTimeout * 1000);
        (new \ReflectionProperty(Connection::class, 'claimInterval'))->setValue($connection, $claimInterval / 1000);
    }

    private function getConnectionConsumer(Connection $connection): string
    {
        return (new \ReflectionProperty(Connection::class, 'consumer'))->getValue($connection);
    }

    private function getConnectionGroup(Connection $connection): string
    {
        $property = (new \ReflectionClass(Connection::class))->getProperty('group');

        return $property->getValue($connection);
    }

    private function getConnectionStream(Connection $connection): string
    {
        $property = (new \ReflectionClass(Connection::class))->getProperty('stream');

        return $property->getValue($connection);
    }

    private function skipIfRedisClusterUnavailable()
    {
        try {
            new \RedisCluster(null, getenv('REDIS_CLUSTER_HOSTS') ? explode(' ', getenv('REDIS_CLUSTER_HOSTS')) : []);
        } catch (\Exception $e) {
            self::markTestSkipped($e->getMessage());
        }
    }

    protected function createRedisClient(): \Redis|Relay
    {
        return new \Redis();
    }
}
