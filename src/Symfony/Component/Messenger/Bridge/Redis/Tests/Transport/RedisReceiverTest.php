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
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Serializer as SerializerComponent;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

class RedisReceiverTest extends TestCase
{
    private const RAW_MESSAGE_BODY = '{"message": "Hi"}';

    #[DataProvider('redisEnvelopeProvider')]
    public function testItReturnsTheDecodedMessageToTheHandler(array $redisEnvelope, $expectedMessage, SerializerInterface $serializer)
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([$redisEnvelope]);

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

    public function testGetUsesFetchSizeWhenProvided()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );
        $redisEnvelope = [
            'id' => 1,
            'data' => [
                'message' => json_encode([
                    'body' => '{"message": "Hi"}',
                    'headers' => [
                        'type' => DummyMessage::class,
                    ],
                ]),
            ],
        ];

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('get')->with(7)->willReturn([$redisEnvelope]);

        $receiver = new RedisReceiver($connection, $serializer);
        $actualEnvelopes = $receiver->get(7);

        $this->assertCount(1, $actualEnvelopes);
    }

    public function testAStreamEntryThatIsNotAMessengerEnvelopeIsNotSentAgainAsAMessage()
    {
        // the serializer of the Redis extension can turn the fields of an entry into arrays
        $entries = [
            ['message' => '12345', 'body' => '{"message":"Hi"}', 'headers' => ['type' => DummyMessage::class]],
            ['message' => 'foo', 'body' => "\xFF\xFE", 'headers' => ['type' => DummyMessage::class]],
            ['body' => '{"message":"Hi"}', 'headers' => '{"type":', 'note' => ['type' => DummyMessage::class]],
            ['body' => '{"message":"Hi"}', 'headers' => ['type' => DummyMessage::class]],
            ['message' => ['type' => DummyMessage::class], 'body' => '{"message":"Hi"}'],
        ];
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn(array_map(static fn ($i) => ['id' => (string) ($i + 1), 'data' => $entries[$i]], array_keys($entries)));

        $receiver = new RedisReceiver($connection, new SigningSerializer(new Serializer(), 'secret'));
        $failureTransportSerializer = new SigningSerializer(new Serializer(), 'secret', acceptUnverified: true);
        $envelopes = $receiver->get(\count($entries));

        $this->assertCount(\count($entries), $envelopes);

        foreach ($envelopes as $i => $envelope) {
            $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
            // no serializer checked the entry: a failure transport that signs it again must not turn its fields into a message
            $this->assertInstanceOf(MessageDecodingFailedException::class, $failureTransportSerializer->decode($failureTransportSerializer->encode($envelope))->getMessage());
            $this->assertSame(array_filter($entries[$i], 'is_string'), $envelope->getMessage()->encodedEnvelope);
        }
    }

    public function testItReturnsMultipleDecodedMessagesWhenAvailable()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hi"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
            [
                'id' => '2',
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hello"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = $receiver->get(2);

        $this->assertCount(2, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
        $this->assertEquals(new DummyMessage('Hello'), $envelopes[1]->getMessage());
    }

    public function testGetRefetchesAfterAllNullDataBatchWithoutGrowingTheStack()
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('get')
            ->willReturnOnConsecutiveCalls(
                [
                    ['id' => '1', 'data' => null],
                    ['id' => '2', 'data' => null],
                ],
                null,
            );
        $connection->expects($this->exactly(2))->method('reject');

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $this->assertSame([], $receiver->get());
    }

    public function testGetReturnsTheRestOfTheBatchWhenRejectingAnEntryWithoutDataFails()
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('get')->willReturn([
            ['id' => '1', 'data' => null],
            [
                'id' => '2',
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hi"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
        ]);
        $connection->expects($this->once())->method('reject')->with('1')
            ->willThrowException(new TransportException('Connection lost', 0, new \RuntimeException('Connection lost')));

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = $receiver->get(2);

        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
        $this->assertSame('2', $envelopes[0]->last(RedisReceivedStamp::class)->getId());
    }

    public function testGetThrowsWhenRejectingTheOnlyEntryWithoutDataFails()
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('get')->willReturn([['id' => '1', 'data' => null]]);
        $connection->expects($this->once())->method('reject')->with('1')
            ->willThrowException($exception = new TransportException('Connection lost', 0, new \RuntimeException('Connection lost')));

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $this->expectExceptionObject($exception);
        $receiver->get();
    }

    #[DataProvider('rejectedRedisEnvelopeProvider')]
    public function testItRejectTheMessageIfThereIsAMessageDecodingFailedException(array $redisEnvelope)
    {
        $serializer = $this->createStub(PhpSerializer::class);
        $serializer->method('decode')->willThrowException(new MessageDecodingFailedException());

        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([$redisEnvelope]);

        $receiver = new RedisReceiver($connection, $serializer);
        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelopes[0]->getMessage());
    }

    public function testSkippingDeletedEntriesDoesNotGrowTheCallStack()
    {
        $connection = $this->createMock(Connection::class);
        $depths = [];
        $connection->method('get')->willReturnCallback(static function () use (&$depths) {
            $depths[] = \count(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

            return \count($depths) > 10 ? null : [['id' => (string) \count($depths), 'data' => null]];
        });
        $connection->expects($this->exactly(10))->method('reject');

        $this->assertSame([], (new RedisReceiver($connection))->get());
        $this->assertSame($depths[0], end($depths));
    }

    public function testItRejectsAStreamEntryThatIsNotAMessengerEnvelope()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            ['id' => '1', 'data' => ['message' => '12345']],
            ['id' => '2', 'data' => ['message' => '"a string"']],
            ['id' => '3', 'data' => ['message' => 'false']],
            ['id' => '4', 'data' => ['message' => 'foo']],
            ['id' => '5', 'data' => ['foo' => 'bar']],
            ['id' => '6', 'data' => ['message' => '{"body":["foo"],"headers":{"type":"bar"}}']],
            ['id' => '7', 'data' => ['message' => 's:3:"foo";']],
            ['id' => '8', 'data' => ['message' => 's:99:"{}";']],
            ['id' => '9', 'data' => ['message' => 'O:8:"stdClass":0:{}']],
            ['id' => '10', 'data' => ['message' => 'a:2:{s:4:"body";s:3:"foo";s:7:"headers";a:0:{}}']],
        ]);

        $receiver = new RedisReceiver($connection, new PhpSerializer());
        $envelopes = $receiver->get(10);

        $this->assertCount(10, $envelopes);

        foreach ($envelopes as $i => $envelope) {
            $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
            $this->assertSame((string) ($i + 1), $envelope->last(RedisReceivedStamp::class)->getId());
        }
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

    public function testRelease()
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('release')->with('redisid-123');

        $receiver = new RedisReceiver($connection);
        $this->assertInstanceOf(ReleasableReceiverInterface::class, $receiver);
        $receiver->release(new Envelope(new DummyMessage('foo'), [new RedisReceivedStamp('redisid-123')]));
    }

    public function testAllReturnsAllMessages()
    {
        $messages = [
            [
                'id' => '1',
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hi"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
            [
                'id' => '2',
                'data' => [
                    'message' => json_encode([
                        'body' => '{"message": "Hello"}',
                        'headers' => [
                            'type' => DummyMessage::class,
                        ],
                    ]),
                ],
            ],
        ];

        $connection = $this->createStub(Connection::class);
        $connection->method('findAllInBatches')->willReturnCallback(static fn () => yield from $messages);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = iterator_to_array($receiver->all());
        $this->assertCount(2, $envelopes);

        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
        $this->assertEquals(new DummyMessage('Hello'), $envelopes[1]->getMessage());

        $this->assertNotNull($envelopes[0]->last(TransportMessageIdStamp::class));
        $this->assertNotNull($envelopes[0]->last(RedisReceivedStamp::class));
        $this->assertNotNull($envelopes[1]->last(TransportMessageIdStamp::class));
        $this->assertNotNull($envelopes[1]->last(RedisReceivedStamp::class));
    }

    public function testAllWithLimit()
    {
        $messages = [
            [
                'id' => '1',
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

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('findAll')->with(1)->willReturn($messages);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = iterator_to_array($receiver->all(1));
        $this->assertCount(1, $envelopes);
    }

    public function testGetReturnsRawXaddMessagesToTheHandler()
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => [],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'body' => self::RAW_MESSAGE_BODY,
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
        $this->assertNotNull($envelopes[0]->last(TransportMessageIdStamp::class));
        $this->assertNotNull($envelopes[0]->last(RedisReceivedStamp::class));
    }

    public function testGetPassesTheRawXaddHeadersFieldToTheSerializer()
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => ['type' => DummyMessage::class],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'body' => self::RAW_MESSAGE_BODY,
                    'headers' => json_encode(['type' => DummyMessage::class]),
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
    }

    public function testGetIgnoresARawXaddHeadersFieldThatIsNotAJsonObject()
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => [],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'body' => self::RAW_MESSAGE_BODY,
                    'headers' => '12345',
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $this->assertCount(1, $receiver->get());
    }

    public function testGetReportsARawXaddHeadersFieldThatIsNotJson()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'body' => self::RAW_MESSAGE_BODY,
                    'headers' => 'not-json',
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelopes[0]->getMessage());
        $this->assertStringContainsString('Could not decode the Redis stream entry', $envelopes[0]->getMessage()->getMessage());
        $this->assertNotNull($envelopes[0]->last(RedisReceivedStamp::class));
    }

    public function testGetReportsAMessageFieldThatIsNotJson()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'message' => 'invalid-json',
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = $receiver->get();

        $this->assertCount(1, $envelopes);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelopes[0]->getMessage());
        $this->assertStringContainsString('Could not decode the Redis stream entry', $envelopes[0]->getMessage()->getMessage());
        $this->assertNotNull($envelopes[0]->last(RedisReceivedStamp::class));
    }

    public function testGetKeepsIntegersLargerThanPhpIntMaxIntact()
    {
        $decoded = null;
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->willReturnCallback(static function (array $encodedEnvelope) use (&$decoded) {
                $decoded = $encodedEnvelope;

                return new Envelope(new DummyMessage('Hi'));
            });

        $connection = $this->createStub(Connection::class);
        $connection->method('get')->willReturn([
            [
                'id' => '1',
                'data' => [
                    'message' => '{"id":9223372036854775808}',
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $this->assertCount(1, $receiver->get());
        $this->assertSame(['id' => '9223372036854775808'], $decoded);
    }

    public function testAllReturnsRawXaddMessages()
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => [],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $connection = $this->createStub(Connection::class);
        $connection->method('findAllInBatches')->willReturnCallback(static fn () => yield from [
            [
                'id' => '1',
                'data' => [
                    'body' => self::RAW_MESSAGE_BODY,
                ],
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $envelopes = iterator_to_array($receiver->all());

        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
        $this->assertNotNull($envelopes[0]->last(TransportMessageIdStamp::class));
        $this->assertNotNull($envelopes[0]->last(RedisReceivedStamp::class));
    }

    public function testAllSkipsInvalidMessages()
    {
        $messages = [
            [
                'id' => '1',
                'data' => null,
            ],
            [
                'id' => '2',
                'data' => [
                    'message' => 'invalid-json',
                ],
            ],
            [
                'id' => '3',
                'data' => [
                    'headers' => [],
                ],
            ],
            [
                'id' => '4',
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

        $connection = $this->createStub(Connection::class);
        $connection->method('findAllInBatches')->willReturnCallback(static fn () => yield from $messages);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelopes = iterator_to_array($receiver->all());
        $this->assertCount(1, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
    }

    public function testFindReturnsMessageById()
    {
        $message = [
            'id' => '123',
            'data' => [
                'message' => json_encode([
                    'body' => '{"message": "Hi"}',
                    'headers' => [
                        'type' => DummyMessage::class,
                    ],
                ]),
            ],
        ];

        $connection = $this->createStub(Connection::class);
        $connection->method('find')->willReturn($message);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelope = $receiver->find('123');
        $this->assertNotNull($envelope);
        $this->assertEquals(new DummyMessage('Hi'), $envelope->getMessage());
        $this->assertNotNull($envelope->last(TransportMessageIdStamp::class));
        $this->assertNotNull($envelope->last(RedisReceivedStamp::class));
    }

    public function testFindReturnsNullForNonExistentMessage()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('find')->willReturn(null);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelope = $receiver->find('999');
        $this->assertNull($envelope);
    }

    public function testFindReturnsRawXaddMessageById()
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => [],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $connection = $this->createStub(Connection::class);
        $connection->method('find')->willReturn([
            'id' => '123',
            'data' => [
                'body' => self::RAW_MESSAGE_BODY,
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $envelope = $receiver->find('123');

        $this->assertNotNull($envelope);
        $this->assertEquals(new DummyMessage('Hi'), $envelope->getMessage());
        $this->assertNotNull($envelope->last(TransportMessageIdStamp::class));
        $this->assertNotNull($envelope->last(RedisReceivedStamp::class));
    }

    public function testFindPassesTheRawXaddHeadersFieldToTheSerializer()
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => ['type' => DummyMessage::class],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $connection = $this->createStub(Connection::class);
        $connection->method('find')->willReturn([
            'id' => '123',
            'data' => [
                'body' => self::RAW_MESSAGE_BODY,
                'headers' => json_encode(['type' => DummyMessage::class]),
            ],
        ]);

        $receiver = new RedisReceiver($connection, $serializer);

        $this->assertNotNull($receiver->find('123'));
    }

    public function testFindReturnsNullForInvalidJson()
    {
        $message = [
            'id' => '123',
            'data' => [
                'message' => 'invalid-json',
            ],
        ];

        $connection = $this->createStub(Connection::class);
        $connection->method('find')->willReturn($message);

        $receiver = new RedisReceiver($connection, new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        ));

        $envelope = $receiver->find('123');
        $this->assertNull($envelope);
    }
}
