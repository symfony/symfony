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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Redis\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Redis\Tests\Fixtures\ExternalMessage;
use Symfony\Component\Messenger\Bridge\Redis\Tests\Fixtures\ExternalMessageSerializer;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisReceivedStamp;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisReceiver;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Serializer as SerializerComponent;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

class RedisReceiverTest extends TestCase
{
    #[DataProvider('redisEnvelopeProvider')]
    public function testItReturnsTheDecodedMessageToTheHandler(array $redisEnvelope, $expectedMessage, SerializerInterface $serializer)
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn($redisEnvelope);

        $receiver = new RedisReceiver($connection, $serializer);
        $actualEnvelopes = $receiver->get();
        $this->assertCount(1, $actualEnvelopes);
        /** @var Envelope $actualEnvelope */
        $actualEnvelope = $actualEnvelopes[0];
        $this->assertEquals($expectedMessage, $actualEnvelope->getMessage());

        /** @var TransportMessageIdStamp $transportMessageIdStamp */
        $transportMessageIdStamp = $actualEnvelope->last(TransportMessageIdStamp::class);
        $this->assertNotNull($transportMessageIdStamp);
        $this->assertSame($redisEnvelope['id'], $transportMessageIdStamp->getId());
    }

    #[DataProvider('rejectedRedisEnvelopeProvider')]
    public function testItRejectTheMessageIfThereIsAMessageDecodingFailedException(array $redisEnvelope)
    {
        $this->expectException(MessageDecodingFailedException::class);

        $serializer = $this->createStub(PhpSerializer::class);
        $serializer->method('decode')->willThrowException(new MessageDecodingFailedException());

        $connection = $this->createMock(Connection::class);
        $connection->method('get')->willReturn($redisEnvelope);
        $connection->expects($this->once())->method('reject');

        $receiver = new RedisReceiver($connection, $serializer);
        $receiver->get();
    }

    public function testSkippingDeletedEntriesDoesNotGrowTheCallStack()
    {
        $connection = $this->createMock(Connection::class);
        $depths = [];
        $connection->method('get')->willReturnCallback(static function () use (&$depths) {
            $depths[] = \count(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

            return \count($depths) > 10 ? null : ['id' => (string) \count($depths), 'data' => null];
        });
        $connection->expects($this->exactly(10))->method('reject');

        $this->assertSame([], (new RedisReceiver($connection))->get());
        $this->assertSame($depths[0], end($depths));
    }

    public function testItRejectsAStreamEntryThatIsNotAMessengerEnvelope()
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('get')->willReturnOnConsecutiveCalls(
            ['id' => '1', 'data' => ['message' => '12345']],
            ['id' => '2', 'data' => ['message' => '"a string"']],
            ['id' => '3', 'data' => ['message' => 'false']],
            ['id' => '4', 'data' => ['message' => 'foo']],
            ['id' => '5', 'data' => ['foo' => 'bar']],
            ['id' => '6', 'data' => ['message' => '{"body":["foo"],"headers":{"type":"bar"}}']],
        );
        $rejected = [];
        $connection->expects($this->exactly(6))->method('reject')->willReturnCallback(static function (string $id) use (&$rejected) {
            $rejected[] = $id;
        });

        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())->method('decode')->with(['body' => null, 'headers' => ['type' => 'bar']])->willThrowException(new MessageDecodingFailedException());

        $receiver = new RedisReceiver($connection, $serializer);

        for ($i = 1; $i <= 6; ++$i) {
            try {
                $receiver->get();
                $this->fail(\sprintf('Entry "%d" should be rejected.', $i));
            } catch (MessageDecodingFailedException) {
            }
        }

        $this->assertSame(['1', '2', '3', '4', '5', '6'], $rejected);
    }

    public static function redisEnvelopeProvider(): \Generator
    {
        yield [
            [
                'id' => 1,
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hi"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
            new DummyMessage('Hi'),
            new Serializer(
                new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
            ),
        ];

        yield 'entry added with the PHP serializer of the Redis extension' => [
            [
                'id' => 3,
                'data' => [
                    'message' => serialize(json_encode([
                        'body' => '{"message": "Hi"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ])),
                ],
            ],
            new DummyMessage('Hi'),
            new Serializer(
                new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
            ),
        ];

        yield [
            [
                'id' => 2,
                'data' => [
                    'message' => json_encode([
                        'foo' => 'fooValue',
                        'bar' => [
                            'baz' => 'bazValue',
                        ],
                    ]),
                ],
            ],
            (new ExternalMessage('fooValue'))->setBar(['baz' => 'bazValue']),
            new ExternalMessageSerializer(),
        ];
    }

    public static function rejectedRedisEnvelopeProvider(): \Generator
    {
        yield [
            [
                'id' => 1,
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hi"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
        ];

        yield [
            [
                'id' => 2,
                'data' => [
                    'message' => json_encode([
                        'foo' => 'fooValue',
                        'bar' => [
                            'baz' => 'bazValue',
                        ],
                    ]),
                ],
            ],
        ];
    }

    public function testKeepalive()
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('keepalive')->with('redisid-123');

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));
        $receiver->keepalive(new Envelope(new DummyMessage('foo'), [new RedisReceivedStamp('redisid-123')]));
    }
}
