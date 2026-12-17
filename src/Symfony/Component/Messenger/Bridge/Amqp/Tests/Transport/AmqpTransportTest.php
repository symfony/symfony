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
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;

#[RequiresPhpExtension('amqp')]
class AmqpTransportTest extends TestCase
{
    public function testItIsATransport()
    {
        $transport = $this->getTransport();

        $this->assertInstanceOf(TransportInterface::class, $transport);
    }

    public function testReceivesMessages()
    {
        $transport = $this->getTransport(
            $serializer = $this->createMock(SerializerInterface::class),
            $connection = $this->createMock(Connection::class)
        );

        $decodedMessage = new DummyMessage('Decoded.');

        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getBody')->willReturn('body');
        $amqpEnvelope->method('getHeaders')->willReturn(['my' => 'header']);
        $amqpEnvelope->method('getRoutingKey')->willReturn('routing_key');

        $serializer->expects($this->once())->method('decode')->with(['body' => 'body', 'headers' => ['my' => 'header'], 'extra' => ['routing_key' => 'routing_key']])->willReturn(new Envelope($decodedMessage));
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->once())->method('get')->with('queueName')->willReturn($amqpEnvelope);

        $envelopes = iterator_to_array($transport->get());
        $this->assertSame($decodedMessage, $envelopes[0]->getMessage());
    }

    public function testKeepalive()
    {
        $transport = $this->getTransport(
            null,
            $connection = $this->createMock(Connection::class),
        );

        $connection->expects($this->once())->method('keepalive');

        $transport->keepalive(new Envelope(new DummyMessage('foo'), [new AmqpReceivedStamp($this->createStub(\AMQPEnvelope::class), 'queueName')]));
    }

    public function testWorkerGetsEachMessageWhenItIsReadyToHandleIt()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willReturnCallback(static fn (): Envelope => new Envelope(new DummyMessage('Decoded.')));

        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['queueName']);
        $connection->expects($this->once())->method('get')->with('queueName')->willReturn($this->createStub(\AMQPEnvelope::class));
        $connection->expects($this->once())->method('keepalive');

        $worker = null;
        $handler = static function () use (&$worker) {
            $worker->keepalive(30);
            $worker->stop();
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);

        $worker = new Worker([$this->getTransport($serializer, $connection)], $bus);
        $worker->run(['fetch_size' => 2]);
    }

    public function testSendBatch()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => '...']);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('publishBatch')->with([['...', [], 0, null], ['...', [], 0, null]])->willReturn([]);

        $envelopes = [new Envelope(new DummyMessage('a')), new Envelope(new DummyMessage('b'))];

        $this->assertSame($envelopes, $this->getTransport($serializer, $connection)->sendBatch($envelopes));
    }

    private function getTransport(?SerializerInterface $serializer = null, ?Connection $connection = null): AmqpTransport
    {
        $serializer ??= $this->createStub(SerializerInterface::class);
        $connection ??= $this->createStub(Connection::class);

        return new AmqpTransport($connection, $serializer);
    }
}
