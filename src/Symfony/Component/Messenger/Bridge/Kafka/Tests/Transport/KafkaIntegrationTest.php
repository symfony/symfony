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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaReceivedStamp;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaStamp;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaTransport;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\ClaimCheckSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

#[RequiresPhpExtension('rdkafka')]
#[Group('integration')]
class KafkaIntegrationTest extends TestCase
{
    public function testBatchReportsWhichRecordsReachedKafka()
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $transport = (new KafkaTransportFactory())->createTransport('kafka://'.$broker.'/test-topic', [
            'producer' => ['message.max.bytes' => 1024],
        ], new PhpSerializer());
        $set = [
            0 => new Envelope(new \stdClass()),
            'large' => new Envelope((object) ['data' => str_repeat('x', 2048)]),
            42 => new Envelope(new \stdClass()),
        ];

        try {
            $transport->sendBatch($set);
            $this->fail('The second record exceeds the configured maximum size.');
        } catch (BatchSendFailedException $e) {
            $this->assertSame([0, 42], array_keys($e->getEnvelopes()));
            $this->assertSame(['large'], array_keys($e->getExceptions()));
        }

        $this->assertNotNull($transport->send($set[0])->last(TransportMessageIdStamp::class));
        $transport->close();
    }

    public function testOnlySettledOffsetsSurviveAChangeOfConsumer()
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $group = 'messenger-'.bin2hex(random_bytes(8));
        $serializer = new ClaimCheckSerializer(new PhpSerializer(), new ArrayAdapter(), 512);
        $create = static fn () => (new KafkaTransportFactory())->createTransport('kafka://'.$broker.'/test-topic', ['group_id' => $group, 'consumer' => ['auto.offset.reset' => 'earliest']], $serializer);
        $transport = $create();
        $stamp = new KafkaStamp($group, 0, ['source' => 'orders']);
        $large = (object) ['data' => str_repeat('x', 1024)];
        $sent = $transport->sendBatch([
            'first' => new Envelope($large, [$stamp]),
            'second' => new Envelope((object) ['data' => 'second'], [$stamp]),
            'third' => new Envelope((object) ['data' => 'third'], [$stamp]),
        ]);
        $this->assertSame(['first', 'second', 'third'], array_keys($sent));

        $first = $this->receive($transport, $group);
        $this->assertEquals($large, $first->getMessage());
        $this->assertSame('orders', $first->last(KafkaReceivedStamp::class)->headers['source']);
        $this->assertSame('1', $first->last(KafkaReceivedStamp::class)->headers['X-Symfony-Messenger-Claim-Check']);
        $this->assertSame(0, $first->last(KafkaReceivedStamp::class)->partition);
        $this->assertSame($sent['first']->last(TransportMessageIdStamp::class)->getId(), $first->last(TransportMessageIdStamp::class)->getId());
        $this->assertSame([], $transport->get(10));
        $transport->close();

        $other = $create();
        $redelivered = $this->receive($other, $group);
        $this->assertSame($first->last(KafkaReceivedStamp::class)->offset, $redelivered->last(KafkaReceivedStamp::class)->offset);
        try {
            $other->ack($first);
            $this->fail('A previous delivery cannot acknowledge the new one.');
        } catch (LogicException) {
        }
        $other->ack($redelivered);
        $second = $this->receive($other, $group);
        $this->assertSame('second', $second->getMessage()->data);
        $other->reject($second);
        $other->close();

        $third = $this->receive($transport, $group);
        $this->assertSame('third', $third->getMessage()->data);
        $transport->ack($third);
        $transport->close();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetryCommitsTheOriginalOffsetOnlyAfterPublishing(bool $failToPublish)
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $group = 'messenger-'.bin2hex(random_bytes(8));
        $factory = new KafkaTransportFactory();
        $dsn = 'kafka://'.$broker.'/test-topic';
        $serializer = new PhpSerializer();
        $producer = $factory->createTransport($dsn, [], $serializer);
        $message = (object) ['data' => str_repeat('x', 2048)];
        $original = $producer->send(new Envelope($message, [new KafkaStamp($group, 0)]));
        $producer->close();

        $options = ['group_id' => $group, 'consumer' => ['auto.offset.reset' => 'earliest']];
        if ($failToPublish) {
            $options['producer'] = ['message.max.bytes' => 1024];
        }
        $transport = $factory->createTransport($dsn, $options, $serializer);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use ($group) {
            if ($group === $envelope->last(KafkaReceivedStamp::class)->key) {
                throw new \RuntimeException('Handler failed.');
            }

            return $envelope;
        });
        $dispatcher = new EventDispatcher();
        $senders = new ServiceLocator(['orders' => static fn () => $transport]);
        $strategies = new ServiceLocator(['orders' => static fn () => new MultiplierRetryStrategy(1, 0)]);
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($senders, $strategies, null, $dispatcher));
        $worker = new Worker(['orders' => $transport], $bus, $dispatcher);
        $dispatcher->addListener(WorkerMessageRetriedEvent::class, $worker->stop(...));

        try {
            $worker->run(['time_limit' => 15, 'sleep' => 0]);
            $this->assertFalse($failToPublish);
        } catch (TransportException $e) {
            if (!$failToPublish) {
                throw $e;
            }
            $this->assertSame(\RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE, $e->getPrevious()?->getCode());
        }

        $other = $factory->createTransport($dsn, $options, $serializer);
        $next = $this->receive($other, $group);
        $this->assertEquals($message, $next->getMessage());
        $this->assertSame([], $next->last(KafkaReceivedStamp::class)->headers);
        $this->assertSame(0, $next->last(KafkaReceivedStamp::class)->partition);
        $this->assertSame($failToPublish ? 0 : 1, RedeliveryStamp::getRetryCountFromEnvelope($next));
        $this->assertSame($failToPublish, $original->last(TransportMessageIdStamp::class)->getId() === $next->last(TransportMessageIdStamp::class)->getId());
        $other->ack($next);
        $other->close();
    }

    private function receive(KafkaTransport $transport, string $key): Envelope
    {
        $deadline = microtime(true) + 15;
        do {
            if (!$envelopes = iterator_to_array($transport->get(10), false)) {
                continue;
            }

            $this->assertCount(1, $envelopes);
            $envelope = $envelopes[0];
            if ($key === $envelope->last(KafkaReceivedStamp::class)->key) {
                return $envelope;
            }
            $transport->ack($envelope);
        } while (microtime(true) < $deadline);

        $this->fail('Timed out waiting for a Kafka record.');
    }
}
