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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaReceivedStamp;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaSender;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaStamp;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaTransport;
use Symfony\Component\Messenger\Bridge\Kafka\Transport\KafkaTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\ClaimCheckSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

#[RequiresPhpExtension('rdkafka')]
#[Group('integration')]
// Keep native Kafka clients out of the shared integration test process at shutdown.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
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

    public function testDeliveryCallbackDoesNotKeepTheSenderAlive()
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $sender = new KafkaSender('test-topic', ['bootstrap.servers' => $broker], new PhpSerializer());
        $reference = \WeakReference::create($sender);
        $sender->send(new Envelope(new \stdClass()));
        unset($sender);
        gc_collect_cycles();

        $this->assertNull($reference->get());
    }

    public function testFirstDeliveryIsNotSkippedWhenTheGroupHasNoCommittedOffset()
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $transport = (new KafkaTransportFactory())->createTransport('kafka://'.$broker.'/test-topic', ['group_id' => 'messenger-'.bin2hex(random_bytes(8))], new PhpSerializer());
        $transport->send(new Envelope(new \stdClass()));

        // Do not commit any offsets in this group before closing the consumer.
        $first = $this->receive($transport);
        $transport->close();

        $next = $this->receive($transport);
        $this->assertSame($first->last(TransportMessageIdStamp::class)->getId(), $next->last(TransportMessageIdStamp::class)->getId());
        $transport->ack($next);
        $transport->close();
    }

    public function testWorkerReceivesASkippedRecordAgain()
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $transport = (new KafkaTransportFactory())->createTransport('kafka://'.$broker.'/test-topic', ['group_id' => 'messenger-'.bin2hex(random_bytes(8))], new PhpSerializer());
        $transport->send(new Envelope(new \stdClass()));

        $dispatcher = new EventDispatcher();
        $worker = new Worker(['orders' => $transport], new MessageBus(), $dispatcher);
        $ids = [];
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function (WorkerMessageReceivedEvent $event) use (&$ids, $worker) {
            $ids[] = $event->getEnvelope()->last(TransportMessageIdStamp::class)->getId();
            if (1 === \count($ids)) {
                $event->shouldHandle(false);
            } else {
                $worker->stop();
            }
        });

        $worker->run(['time_limit' => 15, 'sleep' => 10000]);

        $this->assertCount(2, $ids);
        $this->assertSame($ids[0], $ids[1]);
    }

    public function testOnlySettledOffsetsSurviveAChangeOfConsumer()
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $group = 'messenger-'.bin2hex(random_bytes(8));
        $serializer = new ClaimCheckSerializer(new PhpSerializer(), new ArrayAdapter(), 512);
        $create = static fn () => (new KafkaTransportFactory())->createTransport('kafka://'.$broker.'/test-topic', ['group_id' => $group], $serializer);
        $transport = $create();
        $stamp = new KafkaStamp($group, 0, ['source' => 'orders']);
        $large = (object) ['data' => str_repeat('x', 1024)];
        $sent = $transport->sendBatch([
            'first' => new Envelope($large, [$stamp]),
            'second' => new Envelope((object) ['data' => 'second'], [new KafkaStamp($group, 0)]),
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
        $this->assertSame([], $second->last(KafkaReceivedStamp::class)->headers);
        $other->reject($second);
        $other->close();

        $third = $this->receive($transport, $group);
        $this->assertSame('third', $third->getMessage()->data);
        $transport->ack($third);
        $transport->close();
    }

    #[TestWith([false, null])]
    #[TestWith([false, 60000])]
    #[TestWith([true, null])]
    public function testRetryCommitsTheOriginalOffsetOnlyAfterPublishing(bool $failToPublish, ?int $retryDelay)
    {
        if (!$broker = getenv('KAFKA_BROKER')) {
            $this->markTestSkipped('Missing KAFKA_BROKER environment variable.');
        }

        $group = 'messenger-'.bin2hex(random_bytes(8));
        $factory = new KafkaTransportFactory();
        $dsn = 'kafka://'.$broker.'/test-topic';
        $pool = new ArrayAdapter();
        $serializer = new ClaimCheckSerializer(new PhpSerializer(), $pool, 65536);

        // The retry fits inline, so it must not inherit the original claim reference headers.
        $producer = $factory->createTransport($dsn, [], new ClaimCheckSerializer(new PhpSerializer(), $pool, 512));
        $message = (object) ['data' => str_repeat('x', 2048)];
        $original = $producer->send(new Envelope($message, [new KafkaStamp($group, 0, ['source' => 'orders'])]));
        $producer->close();

        $options = ['group_id' => $group];
        if ($failToPublish) {
            $options['producer'] = ['message.max.bytes' => 1024];
        }
        $transport = $factory->createTransport($dsn, $options, $serializer);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use ($group, $retryDelay) {
            if ($group === $envelope->last(KafkaReceivedStamp::class)->key) {
                if (null !== $retryDelay) {
                    throw new RecoverableMessageHandlingException('Try again later.', 0, null, $retryDelay);
                }

                throw new \RuntimeException('Handler failed.');
            }

            return $envelope;
        });
        $dispatcher = new EventDispatcher();
        $senders = new ServiceLocator(['orders' => static fn () => $transport]);
        $strategies = new ServiceLocator(['orders' => static fn () => new MultiplierRetryStrategy()]);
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
        $headers = $next->last(KafkaReceivedStamp::class)->headers;
        $this->assertSame('orders', $headers['source'] ?? null);
        if ($failToPublish) {
            $this->assertSame('1', $headers['X-Symfony-Messenger-Claim-Check']);
        } else {
            $this->assertSame(['source' => 'orders'], $headers);
        }
        $this->assertSame(0, $next->last(KafkaReceivedStamp::class)->partition);
        $this->assertSame($failToPublish ? 0 : 1, RedeliveryStamp::getRetryCountFromEnvelope($next));
        $this->assertSame($failToPublish, $original->last(TransportMessageIdStamp::class)->getId() === $next->last(TransportMessageIdStamp::class)->getId());
        $other->ack($next);
        $other->close();
    }

    private function receive(KafkaTransport $transport, ?string $key = null): Envelope
    {
        $deadline = microtime(true) + 15;
        do {
            if (!$envelopes = iterator_to_array($transport->get(10), false)) {
                continue;
            }

            $this->assertCount(1, $envelopes);
            $envelope = $envelopes[0];
            if (null === $key || $key === $envelope->last(KafkaReceivedStamp::class)->key) {
                return $envelope;
            }
            $transport->ack($envelope);
        } while (microtime(true) < $deadline);

        $this->fail('Timed out waiting for a Kafka record.');
    }
}
