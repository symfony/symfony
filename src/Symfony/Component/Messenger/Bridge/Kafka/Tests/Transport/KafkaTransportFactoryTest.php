<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Kafka\Tests\Transport;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaStamp;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaTransport;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\Serialization\ClaimCheckSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

class KafkaTransportFactoryTest extends TestCase
{
    public function testLazyTransport()
    {
        $factory = new KafkaTransportFactory();
        $this->assertTrue($factory->supports('kafka://broker:9092/orders', []));
        $this->assertFalse($factory->supports('amqp://broker/orders', []));
        $transport = $factory->createTransport('kafka://broker:9092,backup:9092/orders', [
            'group_id' => 'erp',
            'kafka_options' => ['security.protocol' => 'SASL_SSL', 'sasl.mechanism' => 'PLAIN'],
        ], new PhpSerializer());
        $this->assertInstanceOf(KafkaTransport::class, $transport);
        $transport->close();
    }

    #[TestWith(['kafka://broker'])]
    #[TestWith(['kafka:///orders'])]
    #[TestWith(['kafka://broker,/orders'])]
    #[TestWith(['kafka://broker/..'])]
    #[TestWith(['kafka://broker/orders', ['group_id' => '']])]
    #[TestWith(['kafka://broker/orders', ['consumer' => ['enable.auto.commit' => 'true']]])]
    #[TestWith(['kafka://broker/orders', ['kafka_options' => ['enable.auto.offset.store' => 'true']]])]
    #[TestWith(['kafka://broker/orders', ['producer' => ['acks' => '0']]])]
    #[TestWith(['kafka://broker/orders', ['producer' => ['topic.acks' => 0]]])]
    #[TestWith(['kafka://broker/orders', ['producer' => ['topic.request.required.acks' => '0']]])]
    #[TestWith(['kafka://broker/orders', ['kafka_options' => ['topic.acks' => '0']]])]
    #[TestWith(['kafka://broker/orders', ['kafka_options' => ['topic.request.required.acks' => 0]]])]
    #[TestWith(['kafka://broker/orders', ['unknown' => true]])]
    public function testInvalidConfiguration(string $dsn, array $options = [])
    {
        $this->expectException(InvalidArgumentException::class);

        (new KafkaTransportFactory())->createTransport($dsn, $options, new PhpSerializer());
    }

    #[TestWith([16])]
    #[TestWith([2048])]
    public function testTypeHeaderIsReservedForInlineMessagesAndClaimReferences(int $size)
    {
        $serializer = new ClaimCheckSerializer(new PhpSerializer(), new ArrayAdapter(), 512);
        $transport = (new KafkaTransportFactory())->createTransport('kafka://broker/orders', [], $serializer);
        $message = (object) ['data' => str_repeat('x', $size)];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Kafka header "type" is reserved for the serializer.');
        $transport->send(new Envelope($message, [new KafkaStamp(null, 0, ['type' => 'orders'])]));
    }

    public function testDelayedMessageIsNotPublishedImmediately()
    {
        $transport = (new KafkaTransportFactory())->createTransport('kafka://broker/orders', [], new PhpSerializer());

        $this->expectException(LogicException::class);
        $transport->send(new Envelope(new \stdClass(), [new DelayStamp(1000)]));
    }
}
