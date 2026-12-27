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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceiver;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Serializer as SerializerComponent;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

#[RequiresPhpExtension('amqp')]
class AmqpReceiverTest extends TestCase
{
    public function testItReturnsTheDecodedMessageToTheHandler()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->once())->method('get')->with('queueName')->willReturn($amqpEnvelope);

        $receiver = new AmqpReceiver($connection, $serializer);
        $actualEnvelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $actualEnvelopes);
        $this->assertEquals(new DummyMessage('Hi'), $actualEnvelopes[0]->getMessage());
    }

    public function testItConsumesWhenAPrefetchCountIsSet()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName', 'otherQueueName']);
        $connection->method('getPrefetchCount')->willReturn(20);
        $connection->expects($this->never())->method('get');
        $connection->expects($this->once())->method('consume')
            ->with(['queueName', 'otherQueueName'], 3)
            ->willReturn([
                ['queueName', $this->createAMQPEnvelope()],
                ['otherQueueName', $this->createAMQPEnvelope()],
            ]);

        $receiver = new AmqpReceiver($connection, $serializer);
        $envelopes = iterator_to_array($receiver->get(3));

        $this->assertCount(2, $envelopes);
        $this->assertEquals(new DummyMessage('Hi'), $envelopes[0]->getMessage());
        $this->assertSame('queueName', $envelopes[0]->last(AmqpReceivedStamp::class)->getQueueName());
        $this->assertSame('otherQueueName', $envelopes[1]->last(AmqpReceivedStamp::class)->getQueueName());
    }

    public function testGetAcceptsFetchSize()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->exactly(2))->method('get')->with('queueName')->willReturnOnConsecutiveCalls($amqpEnvelope, null);

        $receiver = new AmqpReceiver($connection, $serializer);
        $actualEnvelopes = iterator_to_array($receiver->get(7));

        $this->assertCount(1, $actualEnvelopes);
    }

    public function testGetFromQueuesAcceptsFetchSize()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->exactly(2))->method('get')->with('queueName')->willReturnOnConsecutiveCalls($amqpEnvelope, null);

        $receiver = new AmqpReceiver($connection, $serializer);
        $actualEnvelopes = iterator_to_array($receiver->getFromQueues(['queueName'], 7));

        $this->assertCount(1, $actualEnvelopes);
    }

    public function testGetFromQueuesDoesNotFetchMoreThanFetchSizeFromMultipleQueues()
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queue1', 'queue2', 'queue3']);
        $connection->expects($this->exactly(2))->method('get')->willReturnCallback(fn () => $this->createAMQPEnvelope());

        $receiver = new AmqpReceiver($connection, new Serializer(new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])));

        $this->assertCount(1, iterator_to_array($receiver->get(), false));
        $this->assertCount(1, iterator_to_array($receiver->getFromQueues(['queue1', 'queue2', 'queue3']), false));
    }

    public function testGetVisitsQueuesInTurnAcrossCalls()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queue1', 'queue2', 'queue3']);
        $connection->method('get')->willReturnCallback(fn (string $queueName) => 'queue2' === $queueName ? null : $this->createAMQPEnvelope());

        $receiver = new AmqpReceiver($connection, new Serializer(new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])));
        $queueNames = [];

        for ($i = 0; $i < 3; ++$i) {
            foreach ($receiver->get() as $envelope) {
                $queueNames[] = $envelope->last(AmqpReceivedStamp::class)->getQueueName();
            }
        }

        $this->assertSame(['queue1', 'queue3', 'queue1'], $queueNames);
    }

    public function testGetFromQueuesVisitsQueuesInTurnWithAFetchSizeSmallerThanTheNumberOfQueues()
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queue1', 'queue2', 'queue3']);
        $connection->method('get')->willReturnCallback(fn () => $this->createAMQPEnvelope());

        $receiver = new AmqpReceiver($connection, new Serializer(new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])));
        $fetches = [];

        for ($i = 0; $i < 3; ++$i) {
            $queueNames = [];
            foreach ($receiver->getFromQueues(['queue1', 'queue2', 'queue1', 'queue3'], 2) as $envelope) {
                $queueNames[] = $envelope->last(AmqpReceivedStamp::class)->getQueueName();
            }
            $fetches[] = $queueNames;
        }

        $this->assertSame([['queue1', 'queue2'], ['queue3', 'queue1'], ['queue2', 'queue3']], $fetches);
    }

    public function testCollectingMessagesKeepsEveryQueue()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willReturn(new Envelope(new DummyMessage('Hi')));
        $connection = $this->createStub(Connection::class);
        $connection->method('getQueueNames')->willReturn(['first', 'second']);
        $connection->method('get')->willReturn($this->createAMQPEnvelope(), $this->createAMQPEnvelope());

        $messages = iterator_to_array((new AmqpReceiver($connection, $serializer))->get(2));

        $this->assertCount(2, $messages);
        $this->assertSame('first', $messages[0]->last(AmqpReceivedStamp::class)->getQueueName());
        $this->assertSame('second', $messages[1]->last(AmqpReceivedStamp::class)->getQueueName());
    }

    public function testItOnlyGetsMessagesFromConfiguredQueues()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queue1', 'queue2']);
        $connection->expects($this->once())->method('get')->with('queue1')->willReturn($amqpEnvelope);

        $receiver = new AmqpReceiver($connection, $serializer);
        $actualEnvelopes = iterator_to_array($receiver->getFromQueues(['queue1', 'unknown_queue']), false);

        $this->assertCount(1, $actualEnvelopes);
        $this->assertSame('queue1', $actualEnvelopes[0]->last(AmqpReceivedStamp::class)->getQueueName());
    }

    public function testItThrowsATransportExceptionIfItCannotAcknowledgeMessage()
    {
        $this->expectException(TransportException::class);
        $serializer = $this->createStub(SerializerInterface::class);
        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('queue');
        $connection->expects($this->once())->method('ack')->with($amqpEnvelope, 'queueName')->willThrowException(new \AMQPConnectionException());

        $receiver = new AmqpReceiver($connection, $serializer);
        $receiver->ack(new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'queueName')]));
    }

    public function testItThrowsATransportExceptionIfItCannotRejectMessage()
    {
        $this->expectException(TransportException::class);
        $serializer = $this->createStub(SerializerInterface::class);
        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('queue');
        $connection->expects($this->once())->method('nack')->with($amqpEnvelope, 'queueName', \AMQP_NOPARAM)->willThrowException(new \AMQPConnectionException());

        $receiver = new AmqpReceiver($connection, $serializer);
        $receiver->reject(new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'queueName')]));
    }

    public function testItSupportsKeepalive()
    {
        $this->assertInstanceOf(KeepaliveReceiverInterface::class, new AmqpReceiver($this->createStub(Connection::class)));
    }

    public function testItKeepsReceivedMessageAlive()
    {
        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('keepalive');

        $receiver = new AmqpReceiver($connection, $this->createStub(SerializerInterface::class));
        $receiver->keepalive(new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'queueName')]));
    }

    public function testItThrowsATransportExceptionIfItCannotKeepMessageAlive()
    {
        $this->expectException(TransportException::class);

        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('keepalive')->willThrowException(new \AMQPException());

        $receiver = new AmqpReceiver($connection, $this->createStub(SerializerInterface::class));
        $receiver->keepalive(new Envelope(new \stdClass(), [new AmqpReceivedStamp($amqpEnvelope, 'queueName')]));
    }

    public function testTransportMessageIdStampIsCreatedWhenMessageIdIsSet()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new DateTimeNormalizer(), new ArrayDenormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $id = '01946fcb-4bcb-7aa7-9727-dac1c0374443';
        $amqpEnvelope = $this->createAMQPEnvelope($id);

        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->once())->method('get')->with('queueName')->willReturn($amqpEnvelope);

        $receiver = new AmqpReceiver($connection, $serializer);
        $actualEnvelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $actualEnvelopes);

        /** @var Envelope $actualEnvelope */
        $actualEnvelope = $actualEnvelopes[0];
        $this->assertEquals(new DummyMessage('Hi'), $actualEnvelope->getMessage());

        /** @var AmqpReceivedStamp $amqpReceivedStamp */
        $amqpReceivedStamp = $actualEnvelope->last(AmqpReceivedStamp::class);
        $this->assertNotNull($amqpReceivedStamp);
        $this->assertSame($amqpEnvelope->getBody(), $amqpReceivedStamp->getAmqpEnvelope()->getBody());
        $this->assertSame($amqpEnvelope->getHeaders(), $amqpReceivedStamp->getAmqpEnvelope()->getHeaders());
        $this->assertSame($amqpEnvelope->getMessageId(), $amqpReceivedStamp->getAmqpEnvelope()->getMessageId());

        /** @var TransportMessageIdStamp $transportMessageIdStamp */
        $transportMessageIdStamp = $actualEnvelope->last(TransportMessageIdStamp::class);
        $this->assertNotNull($transportMessageIdStamp);
        $this->assertSame($id, $transportMessageIdStamp->getId());
    }

    public function testTransportMessageIdStampIsNotCreatedWhenMessageIdIsNotSet()
    {
        $serializer = new Serializer(
            new SerializerComponent\Serializer([new DateTimeNormalizer(), new ArrayDenormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()])
        );

        $amqpEnvelope = $this->createAMQPEnvelope();

        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->once())->method('get')->with('queueName')->willReturn($amqpEnvelope);

        $receiver = new AmqpReceiver($connection, $serializer);
        $actualEnvelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $actualEnvelopes);

        /** @var Envelope $actualEnvelope */
        $actualEnvelope = $actualEnvelopes[0];
        $this->assertEquals(new DummyMessage('Hi'), $actualEnvelope->getMessage());

        /** @var AmqpReceivedStamp $amqpReceivedStamp */
        $amqpReceivedStamp = $actualEnvelope->last(AmqpReceivedStamp::class);
        $this->assertNotNull($amqpReceivedStamp);
        $this->assertSame($amqpEnvelope->getBody(), $amqpReceivedStamp->getAmqpEnvelope()->getBody());
        $this->assertSame($amqpEnvelope->getHeaders(), $amqpReceivedStamp->getAmqpEnvelope()->getHeaders());
        $this->assertSame($amqpEnvelope->getMessageId(), $amqpReceivedStamp->getAmqpEnvelope()->getMessageId());

        /** @var TransportMessageIdStamp $transportMessageIdStamp */
        $transportMessageIdStamp = $actualEnvelope->last(TransportMessageIdStamp::class);
        $this->assertNull($transportMessageIdStamp);
    }

    public function testItReturnsSerializedEnvelopeWhenDecodingFails()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willThrowException(new MessageDecodingFailedException());

        $amqpEnvelope = $this->createAMQPEnvelope();
        $connection = $this->createStub(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->method('get')->willReturn($amqpEnvelope);

        $receiver = new AmqpReceiver($connection, $serializer);
        $envelopes = iterator_to_array($receiver->get());

        $this->assertCount(1, $envelopes);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelopes[0]->getMessage());
    }

    public function testItPassesTheRoutingKeyToTheSerializer()
    {
        $amqpEnvelope = $this->createAMQPEnvelope();

        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->method('get')->with('queueName')->willReturn($amqpEnvelope);

        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('decode')
            ->with([
                'body' => '{"message": "Hi"}',
                'headers' => ['type' => DummyMessage::class],
                'extra' => ['routing_key' => 'dummy_routing_key'],
            ])
            ->willReturn(new Envelope(new DummyMessage('Hi')));

        $receiver = new AmqpReceiver($connection, $serializer);
        iterator_to_array($receiver->get());
    }

    private function createAMQPEnvelope(?string $messageId = null, string $body = '{"message": "Hi"}'): \AMQPEnvelope
    {
        $envelope = $this->createStub(\AMQPEnvelope::class);
        $envelope->method('getBody')->willReturn($body);
        $envelope->method('getHeaders')->willReturn([
            'type' => DummyMessage::class,
        ]);
        $envelope->method('getMessageId')->willReturn($messageId);
        $envelope->method('getRoutingKey')->willReturn('dummy_routing_key');

        return $envelope;
    }
}
