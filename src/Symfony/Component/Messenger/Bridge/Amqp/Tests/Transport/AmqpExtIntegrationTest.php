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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Amqp\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceiver;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpSender;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\ClaimCheckSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Process\PhpProcess;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer as SerializerComponent;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

#[RequiresPhpExtension('amqp')]
#[Group('integration')]
class AmqpExtIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        if (!getenv('MESSENGER_AMQP_DSN')) {
            $this->markTestSkipped('The "MESSENGER_AMQP_DSN" environment variable is required.');
        }
    }

    public function testItSendsAndReceivesMessages()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);
        $receiver = new AmqpReceiver($connection, $serializer);

        $sender->send($first = new Envelope(new DummyMessage('First')));
        $sender->send($second = new Envelope(new DummyMessage('Second')));

        $envelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $envelopes);
        /** @var Envelope $envelope */
        $envelope = $envelopes[0];
        $this->assertEquals($first->getMessage(), $envelope->getMessage());
        $this->assertInstanceOf(AmqpReceivedStamp::class, $envelope->last(AmqpReceivedStamp::class));

        $envelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $envelopes);
        /** @var Envelope $envelope */
        $envelope = $envelopes[0];
        $this->assertEquals($second->getMessage(), $envelope->getMessage());

        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    public function testItConsumesMessagesWithAPrefetchCount()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), ['prefetch_count' => 10, 'read_timeout' => 0.5]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);
        $receiver = new AmqpReceiver($connection, $serializer);

        $sender->send($first = new Envelope(new DummyMessage('First')));
        $sender->send($second = new Envelope(new DummyMessage('Second')));
        $sender->send($third = new Envelope(new DummyMessage('Third')));

        $envelopes = iterator_to_array($receiver->get(2));
        $this->assertCount(2, $envelopes);
        $this->assertEquals($first->getMessage(), $envelopes[0]->getMessage());
        $this->assertEquals($second->getMessage(), $envelopes[1]->getMessage());
        $this->assertInstanceOf(AmqpReceivedStamp::class, $envelopes[0]->last(AmqpReceivedStamp::class));

        foreach ($envelopes as $envelope) {
            $receiver->ack($envelope);
        }

        // the consumer stays registered from one call to the next
        $envelopes = iterator_to_array($receiver->get(2));
        $this->assertCount(1, $envelopes);
        $this->assertEquals($third->getMessage(), $envelopes[0]->getMessage());
        $receiver->ack($envelopes[0]);

        // an empty queue returns once the read timeout expires
        $this->assertSame([], iterator_to_array($receiver->get(2)));

        $connection->close();
    }

    public function testAConsumingTransportPublishesWhileTheBrokerPushesDeliveries()
    {
        $transport = $this->createTransport(['prefetch_count' => 1, 'confirm_timeout' => 2, 'read_timeout' => 0.5]);

        $transport->send(new Envelope(new DummyMessage('First')));
        $transport->send(new Envelope(new DummyMessage('Second')));

        [$first] = iterator_to_array($transport->get(), false);

        // this is how the worker retries a redelivered message: rejected first, published again afterwards;
        // the reject frees the prefetch slot and "Second" is pushed before the confirm of the publish arrives
        $transport->reject($first);
        usleep(100000);
        $transport->send($first->with(new DelayStamp(500)));

        [$second] = iterator_to_array($transport->get(), false);
        $this->assertEquals(new DummyMessage('Second'), $second->getMessage());

        $transport->ack($second);
        usleep(100000);
        $transport->send(new Envelope(new DummyMessage('Third')));

        [$third] = $this->receiveEnvelopes($transport, 2);
        $this->assertEquals(new DummyMessage('Third'), $third->getMessage());
        $transport->ack($third);

        [$retried] = $this->receiveEnvelopes($transport, 2);
        $this->assertEquals(new DummyMessage('First'), $retried->getMessage());
        $transport->ack($retried);

        $transport->close();
    }

    public function testItSendsABatchOfMessagesAndWaitsForTheirConfirmsOnce()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), ['confirm_timeout' => 2]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);
        $receiver = new AmqpReceiver($connection, $serializer);

        $sender->send(new Envelope(new DummyMessage('First')));

        $envelopes = [
            'a' => new Envelope(new DummyMessage('Second')),
            'b' => new Envelope(new DummyMessage('Delayed'), [new DelayStamp(1000)]),
            'c' => new Envelope(new DummyMessage('Third')),
        ];

        $this->assertSame(['a', 'b', 'c'], array_keys($sender->sendBatch($envelopes)));

        foreach (['First', 'Second', 'Third', 'Delayed'] as $expected) {
            $envelopes = $this->receiveEnvelopes($receiver, 5);
            $this->assertCount(1, $envelopes);
            $this->assertEquals(new DummyMessage($expected), $envelopes[0]->getMessage());
            $receiver->ack($envelopes[0]);
        }
    }

    public function testItTellsWhichMessagesOfABatchTheBrokerRejected()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), [
            'confirm_timeout' => 2,
            'exchange' => ['name' => 'messages_batch'],
            'queues' => ['messages_batch' => ['arguments' => ['x-max-length' => 3, 'x-overflow' => 'reject-publish']]],
        ]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);
        $receiver = new AmqpReceiver($connection, $serializer);

        $sender->send(new Envelope(new DummyMessage('First')));

        $envelopes = [
            'a' => new Envelope(new DummyMessage('Second')),
            'b' => new Envelope(new DummyMessage('Third')),
            'c' => new Envelope(new DummyMessage('Fourth')),
            'd' => new Envelope(new DummyMessage('Fifth')),
        ];

        try {
            $sender->sendBatch($envelopes);
            $this->fail('An exception should have been thrown.');
        } catch (BatchSendFailedException $e) {
            $this->assertSame(['a', 'b'], array_keys($e->getEnvelopes()));
            $this->assertSame(['c', 'd'], array_keys($e->getExceptions()));
            $this->assertInstanceOf(TransportException::class, $e->getExceptions()['c']);
        }

        foreach (['First', 'Second', 'Third'] as $expected) {
            $envelopes = iterator_to_array($receiver->get());
            $this->assertCount(1, $envelopes);
            $this->assertEquals(new DummyMessage($expected), $envelopes[0]->getMessage());
            $receiver->ack($envelopes[0]);
        }

        $this->assertSame([], iterator_to_array($receiver->get()));
    }

    public function testItSendsAndReceivesMessagesThroughDefaultExchange()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), ['exchange' => ['name' => '']]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);
        $receiver = new AmqpReceiver($connection, $serializer);

        $sender->send($first = new Envelope(new DummyMessage('First'), [new AmqpStamp('messages')]));
        $sender->send($second = new Envelope(new DummyMessage('Second'), [new AmqpStamp('messages')]));

        $envelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $envelopes);
        /** @var Envelope $envelope */
        $envelope = $envelopes[0];
        $this->assertEquals($first->getMessage(), $envelope->getMessage());
        $this->assertInstanceOf(AmqpReceivedStamp::class, $envelope->last(AmqpReceivedStamp::class));

        $envelopes = iterator_to_array($receiver->get());
        $this->assertCount(1, $envelopes);
        /** @var Envelope $envelope */
        $envelope = $envelopes[0];
        $this->assertEquals($second->getMessage(), $envelope->getMessage());

        $this->assertEmpty(iterator_to_array($receiver->get()));
    }

    public function testRetryAndDelay()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection);
        $receiver = new AmqpReceiver($connection);

        // send a first message
        $sender->send($first = new Envelope(new DummyMessage('First')));

        // receive it immediately and imitate a redeliver with 2 second delay
        $envelopes = iterator_to_array($receiver->get());
        /** @var Envelope $envelope */
        $envelope = $envelopes[0];
        $newEnvelope = $envelope
            ->with(new DelayStamp(2000))
            ->with(new RedeliveryStamp(1));
        $sender->send($newEnvelope);
        $receiver->ack($envelope);

        // send a 2nd message with a shorter delay and custom routing key
        $customRoutingKeyMessage = new DummyMessage('custom routing key');
        $envelopeCustomRoutingKey = new Envelope($customRoutingKeyMessage, [
            new DelayStamp(1000),
            new AmqpStamp('my_custom_routing_key'),
        ]);
        $sender->send($envelopeCustomRoutingKey);

        // wait for next message (but max at 3 seconds)
        $startTime = microtime(true);
        $envelopes = $this->receiveEnvelopes($receiver, 3);

        // duration should be about 1 second
        $this->assertApproximateDuration($startTime, 1);

        // this should be the custom routing key message first
        $this->assertCount(1, $envelopes);
        /* @var Envelope $envelope */
        $receiver->ack($envelopes[0]);
        $this->assertEquals($customRoutingKeyMessage, $envelopes[0]->getMessage());

        // wait for final message (but max at 3 seconds)
        $envelopes = $this->receiveEnvelopes($receiver, 3);
        // duration should be about 2 seconds
        $this->assertApproximateDuration($startTime, 2);

        /* @var RedeliveryStamp|null $retryStamp */
        // verify the stamp still exists from the last send
        $this->assertCount(1, $envelopes);
        $retryStamp = $envelopes[0]->last(RedeliveryStamp::class);
        $this->assertNotNull($retryStamp);
        $this->assertSame(1, $retryStamp->getRetryCount());

        $receiver->ack($envelope);
    }

    public function testAnExpirationShorterThanTheDelayDoesNotReleaseTheMessageEarly()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection);
        $receiver = new AmqpReceiver($connection);

        $sender->send(new Envelope(new DummyMessage('Retried'), [new AmqpStamp(null, \AMQP_NOPARAM, ['expiration' => '1000'])]));
        $envelopes = iterator_to_array($receiver->get());
        $receiver->ack($envelopes[0]);

        $startTime = microtime(true);
        $sender->send($envelopes[0]->with(new DelayStamp(2000), new RedeliveryStamp(1)));
        $sender->send(new Envelope(new DummyMessage('Delayed'), [new DelayStamp(2000), new AmqpStamp(null, \AMQP_NOPARAM, ['expiration' => '100'])]));

        $envelopes = $this->receiveEnvelopes($receiver, 3);
        $this->assertApproximateDuration($startTime, 2);
        $this->assertCount(1, $envelopes);
        $receiver->ack($envelopes[0]);

        $envelopes = $this->receiveEnvelopes($receiver, 3);
        $this->assertApproximateDuration($startTime, 2);
        $this->assertCount(1, $envelopes);
        $receiver->ack($envelopes[0]);
    }

    public function testRetryAffectsOnlyOriginalQueue()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), [
            'exchange' => [
                'name' => 'messages_topic',
                'type' => 'topic',
                'default_publish_routing_key' => 'topic_routing_key',
            ],
            'queues' => [
                'A' => ['binding_keys' => ['topic_routing_key']],
                'B' => ['binding_keys' => ['topic_routing_key']],
            ],
        ]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection);
        $receiver = new AmqpReceiver($connection);

        // initial delivery: should receive in both queues
        $sender->send(new Envelope(new DummyMessage('Payload')));

        $receivedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(2, $receivedEnvelopes);
        $this->assertArrayHasKey('A', $receivedEnvelopes);
        $this->assertArrayHasKey('B', $receivedEnvelopes);

        // retry: should receive in only "A" queue
        $retryEnvelope = $receivedEnvelopes['A']
            ->with(new DelayStamp(10))
            ->with(new RedeliveryStamp(1));
        $sender->send($retryEnvelope);

        $retriedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(1, $retriedEnvelopes);
        $this->assertArrayHasKey('A', $retriedEnvelopes);
    }

    public function testRetryWithoutDelayAffectsOnlyOriginalQueue()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), [
            'exchange' => [
                'name' => 'messages_fanout',
                'type' => 'fanout',
            ],
            'queues' => [
                'fanout_A' => [],
                'fanout_B' => [],
            ],
        ]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection);
        $receiver = new AmqpReceiver($connection);

        $sender->send(new Envelope(new DummyMessage('Payload')));

        $receivedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(2, $receivedEnvelopes);

        $retryEnvelope = $receivedEnvelopes['fanout_A']
            ->with(new DelayStamp(0))
            ->with(new RedeliveryStamp(1));
        $sender->send($retryEnvelope);

        $retriedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(1, $retriedEnvelopes);
        $this->assertArrayHasKey('fanout_A', $retriedEnvelopes);
    }

    public function testRetryWithoutDelayReachesOriginalQueueOfDirectExchange()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), [
            'exchange' => [
                'name' => 'messages_direct',
                'type' => 'direct',
                'default_publish_routing_key' => 'direct_routing_key',
            ],
            'queues' => [
                'direct_queue' => ['binding_keys' => ['direct_routing_key']],
            ],
        ]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection);
        $receiver = new AmqpReceiver($connection);

        $sender->send(new Envelope(new DummyMessage('Payload')));

        $receivedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertArrayHasKey('direct_queue', $receivedEnvelopes);

        $retryEnvelope = $receivedEnvelopes['direct_queue']
            ->with(new DelayStamp(0))
            ->with(new RedeliveryStamp(1));
        $sender->send($retryEnvelope);

        $retriedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(1, $retriedEnvelopes);
        $this->assertArrayHasKey('direct_queue', $retriedEnvelopes);
    }

    public function testRetryWithoutDelayDoesNotReachTheQueuesOfTheCcHeader()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), [
            'exchange' => [
                'name' => 'messages_cc',
                'type' => 'direct',
                'default_publish_routing_key' => 'cc_main',
            ],
            'queues' => [
                'cc_main' => ['binding_keys' => ['cc_main']],
                'cc_other' => ['binding_keys' => ['cc_other']],
            ],
        ]);
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection);
        $receiver = new AmqpReceiver($connection);

        $sender->send(new Envelope(new DummyMessage('Payload'), [new AmqpStamp(null, \AMQP_NOPARAM, ['headers' => ['CC' => ['cc_other']]])]));

        $receivedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(2, $receivedEnvelopes);

        $retryEnvelope = $receivedEnvelopes['cc_main']
            ->with(new DelayStamp(0))
            ->with(new RedeliveryStamp(1));
        $sender->send($retryEnvelope);

        $retriedEnvelopes = $this->receiveWithQueueName($receiver);
        $this->assertCount(1, $retriedEnvelopes);
        $this->assertArrayHasKey('cc_main', $retriedEnvelopes);
    }

    public function testItReceivesSignals()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);
        $sender->send(new Envelope(new DummyMessage('Hello')));

        $amqpReadTimeout = 30;
        $dsn = getenv('MESSENGER_AMQP_DSN').'?read_timeout='.$amqpReadTimeout;
        $process = new PhpProcess(file_get_contents(__DIR__.'/../Fixtures/long_receiver.php'), null, [
            'COMPONENT_ROOT' => __DIR__.'/../../',
            'DSN' => $dsn,
        ]);

        $process->start();

        $this->waitForOutput($process, $expectedOutput = "Receiving messages...\n");

        $signalTime = microtime(true);
        $timedOutTime = time() + 10;

        // wait for worker started and registered the signal handler
        usleep(100 * 1000); // 100ms

        // immediately after the process has started "booted", kill it
        $process->signal(15);

        while ($process->isRunning() && time() < $timedOutTime) {
            usleep(100 * 1000); // 100ms
        }

        // make sure the process exited, after consuming only the 1 message
        $this->assertFalse($process->isRunning());
        $this->assertLessThan($amqpReadTimeout, microtime(true) - $signalTime);
        $this->assertSame($expectedOutput.<<<'TXT'
            Get envelope with message: Symfony\Component\Messenger\Bridge\Amqp\Tests\Fixtures\DummyMessage
            with stamps: [
                "Symfony\\Component\\Messenger\\Stamp\\SerializedMessageStamp",
                "Symfony\\Component\\Messenger\\Bridge\\Amqp\\Transport\\AmqpReceivedStamp",
                "Symfony\\Component\\Messenger\\Stamp\\ReceivedStamp",
                "Symfony\\Component\\Messenger\\Stamp\\ConsumedByWorkerStamp",
                "Symfony\\Component\\Messenger\\Stamp\\AckStamp"
            ]
            Done.

            TXT,
            $process->getOutput()
        );
    }

    public function testItCountsMessagesInQueue()
    {
        $serializer = $this->createSerializer();

        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        $connection->setup();
        $connection->purgeQueues();

        $sender = new AmqpSender($connection, $serializer);

        $sender->send(new Envelope(new DummyMessage('First')));
        $sender->send(new Envelope(new DummyMessage('Second')));
        $sender->send(new Envelope(new DummyMessage('Third')));

        sleep(1); // give amqp a moment to have the messages ready
        $this->assertSame(3, $connection->countMessagesInQueues());
    }

    public function testTheTransportConnectsAgainAfterBeingClosed()
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        $connection->setup();
        $connection->purgeQueues();
        $transport = new AmqpTransport($connection, $this->createSerializer());
        $transport->send(new Envelope(new DummyMessage('First')));
        $amqpConnection = \WeakReference::create($connection->channel()->getConnection());

        $transport->close();
        $this->assertNull($amqpConnection->get());

        $transport->send(new Envelope(new DummyMessage('Second')));
        $this->assertEquals(new DummyMessage('First'), iterator_to_array($transport->get())[0]->getMessage());
        $this->assertEquals(new DummyMessage('Second'), iterator_to_array($transport->get())[0]->getMessage());
    }

    #[TestWith([['prefetch_count' => 3]])]
    #[TestWith([['prefetch_count' => 3, 'persistent' => 'true']])]
    #[TestWith([[]])]
    #[TestWith([['persistent' => 'true']])]
    public function testClosingTheTransportReleasesTheMessagesItDidNotHandle(array $options)
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), $options);
        $connection->setup();
        $connection->purgeQueues();
        $transport = new AmqpTransport($connection, $this->createSerializer());
        $transport->send(new Envelope(new DummyMessage('First')));
        $transport->send(new Envelope(new DummyMessage('Second')));
        $transport->send(new Envelope(new DummyMessage('Third')));

        $transport->ack(iterator_to_array($transport->get())[0]);
        $transport->close();

        $this->assertSame(2, $transport->getMessageCount());

        $transport->send(new Envelope(new DummyMessage('Fourth')));
        $receiver = new AmqpReceiver(Connection::fromDsn(getenv('MESSENGER_AMQP_DSN')), $this->createSerializer());
        $this->assertEquals(
            [new DummyMessage('Second'), new DummyMessage('Third'), new DummyMessage('Fourth')],
            array_map(static fn (Envelope $envelope) => $envelope->getMessage(), iterator_to_array($receiver->get(10), false)),
        );

        $transport->send(new Envelope(new DummyMessage('Fifth')));
        $envelopes = iterator_to_array($transport->get());
        $this->assertEquals(new DummyMessage('Fifth'), $envelopes[0]->getMessage());
        $transport->ack($envelopes[0]);
        $transport->close();
    }

    #[TestWith([['persistent' => 'true']])]
    #[TestWith([['persistent' => 'true', 'prefetch_count' => 3]])]
    public function testClosingAPersistentTransportThatDidNotConsumeKeepsItsConnection(array $options)
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), $options);
        $connection->setup();
        $connection->purgeQueues();

        $exclusiveQueue = new \AMQPQueue($connection->channel());
        $exclusiveQueue->setFlags(\AMQP_EXCLUSIVE);
        $exclusiveQueue->declareQueue();
        $exclusiveQueueName = $exclusiveQueue->getName();
        unset($exclusiveQueue);
        $connection->close();

        for ($i = 0; $i < 3; ++$i) {
            $transport = new AmqpTransport(Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), $options), $this->createSerializer());
            $transport->send(new Envelope(new DummyMessage('Hello')));
            $transport->close();
        }

        $this->assertNotNull($connection->get($connection->getQueueNames()[0]));
        $connection->close();

        $exclusiveQueue = new \AMQPQueue($connection->channel());
        $exclusiveQueue->setName($exclusiveQueueName);
        $exclusiveQueue->setFlags(\AMQP_PASSIVE);
        $exclusiveQueue->declareQueue();
        $exclusiveQueue->delete();

        $this->assertSame(3, $connection->countMessagesInQueues());
    }

    #[TestWith([[]])]
    #[TestWith([['persistent' => 'true']])]
    public function testClosingATransportWhoseConnectionWasDroppedByTheBroker(array $options)
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), ['prefetch_count' => 3] + $options);
        $connection->setup();
        $connection->purgeQueues();
        $transport = new AmqpTransport($connection, $this->createSerializer());
        $transport->send(new Envelope(new DummyMessage('First')));
        $transport->send(new Envelope(new DummyMessage('Second')));
        iterator_to_array($transport->get());

        // RabbitMQ does not implement the "immediate" flag: it closes the connection when this asynchronous publish arrives
        $connection->exchange()->publish('', null, \AMQP_IMMEDIATE);

        $observer = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'));
        for ($i = 0; 2 !== $observer->countMessagesInQueues() && $i < 100; ++$i) {
            usleep(10000);
        }
        $this->assertSame(2, $observer->countMessagesInQueues());
        $this->assertTrue($connection->channel()->isConnected());

        $transport->close();

        $this->assertSame(2, $transport->getMessageCount());
    }

    public function testAFailedMessageReachesAFailureTransportOnTheDefaultExchange()
    {
        $main = $this->createTransport(['auto_setup' => false, 'exchange' => ['name' => '', 'default_publish_routing_key' => 'messages_main'], 'queues' => ['messages_main' => []]]);
        $failure = $this->createTransport(['auto_setup' => false, 'exchange' => ['name' => '', 'default_publish_routing_key' => 'messages_failed'], 'queues' => ['messages_failed' => []]]);

        $this->assertFailedMessageReachesTheFailureTransport($main, $failure);
    }

    public function testAFailedMessageReachesAFailureTransportOnADirectExchange()
    {
        $main = $this->createTransport();
        $failure = $this->createTransport(['exchange' => ['name' => 'messages_failed', 'type' => 'direct', 'default_publish_routing_key' => 'failed'], 'queues' => ['messages_failed' => ['binding_keys' => ['failed']]]]);

        $this->assertFailedMessageReachesTheFailureTransport($main, $failure);
    }

    public function testAFailedMessageReachesAFailureTransportOnADirectExchangeAfterItsRetries()
    {
        $main = $this->createTransport();
        $failure = $this->createTransport(['exchange' => ['name' => 'messages_failed', 'type' => 'direct', 'default_publish_routing_key' => 'failed'], 'queues' => ['messages_failed' => ['binding_keys' => ['failed']]]]);

        $this->assertFailedMessageReachesTheFailureTransport($main, $failure, 2);
    }

    public function testAFailedMessageReachesAFailureTransportWithoutADefaultRoutingKeyAfterItsRetries()
    {
        $main = $this->createTransport();
        $failure = $this->createTransport(['exchange' => ['name' => 'messages_failed', 'type' => 'direct'], 'queues' => ['messages_failed' => []]]);

        $this->assertFailedMessageReachesTheFailureTransport($main, $failure, 2);
    }

    public function testAFailedMessageDoesNotInheritTheExpirationOfTheOriginalMessage()
    {
        $main = $this->createTransport();
        $failure = $this->createTransport(['exchange' => ['name' => 'messages_failed', 'type' => 'direct', 'default_publish_routing_key' => 'failed'], 'queues' => ['messages_failed' => ['binding_keys' => ['failed']]]]);

        $failed = $this->assertFailedMessageReachesTheFailureTransport($main, $failure, 0, [new AmqpStamp(null, \AMQP_NOPARAM, ['expiration' => '600000'])]);

        $this->assertContains($failed->last(AmqpReceivedStamp::class)->getAmqpEnvelope()->getExpiration(), [null, '']);
    }

    #[TestWith([PhpSerializer::class])]
    #[TestWith([Serializer::class])]
    public function testAClaimIsHandledFromItsRetryOnceItCanBeRetrieved(string $innerSerializerClass)
    {
        [$failures, $handled, $failed, $main] = $this->consumeAClaim($innerSerializerClass, 1);

        $this->assertSame([[0, 'Unable to retrieve the claim check.']], $failures);
        $this->assertEquals([new DummyMessage(str_repeat('x', 1000))], $handled);
        $this->assertSame([], $failed);
        $this->assertSame([], iterator_to_array($main->get(), false));
    }

    #[TestWith([PhpSerializer::class])]
    #[TestWith([Serializer::class])]
    public function testAClaimThatCannotBeRetrievedReachesTheFailureTransportAfterItsRetries(string $innerSerializerClass)
    {
        [$failures, $handled, $failed, $main, $serializer] = $this->consumeAClaim($innerSerializerClass, \PHP_INT_MAX);

        $this->assertSame([[0, 'Unable to retrieve the claim check.'], [1, 'Unable to retrieve the claim check.'], [2, 'Unable to retrieve the claim check.']], $failures);
        $this->assertSame([], $handled);
        $this->assertSame([], iterator_to_array($main->get(), false));
        $this->assertCount(1, $failed);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $failed[0]->getMessage());
        $this->assertEquals(new DummyMessage(str_repeat('x', 1000)), $serializer->decode($failed[0]->getMessage()->encodedEnvelope)->getMessage());
    }

    private function consumeAClaim(string $innerSerializerClass, int $failedDeliveries): array
    {
        $maxRetries = 2;
        $claims = $failures = $handled = [];
        $isPoolDown = false;
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback(function (string $id) use (&$claims, &$isPoolDown): CacheItemInterface {
            if ($isPoolDown) {
                throw new \RuntimeException('The pool is down.');
            }

            $item = $this->createStub(CacheItemInterface::class);
            $item->method('isHit')->willReturn(isset($claims[$id]));
            $item->method('get')->willReturn($claims[$id] ?? null);
            $item->method('set')->willReturnCallback(static function (string $claim) use (&$claims, $id, $item): CacheItemInterface {
                $claims[$id] = $claim;

                return $item;
            });

            return $item;
        });
        $pool->method('save')->willReturn(true);

        $serializer = new ClaimCheckSerializer(new $innerSerializerClass(), $pool, 1000);
        $main = $this->createTransport([], $serializer);
        $failure = $this->createTransport(['exchange' => ['name' => 'messages_failed', 'type' => 'direct', 'default_publish_routing_key' => 'failed'], 'queues' => ['messages_failed' => ['binding_keys' => ['failed']]]], $serializer);

        $main->send(new Envelope(new DummyMessage(str_repeat('x', 1000))));
        $isPoolDown = true;

        $locator = fn (object $service) => $this->createConfiguredStub(ContainerInterface::class, ['has' => true, 'get' => $service]);
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware($locator($serializer)),
            new HandleMessageMiddleware(new HandlersLocator([
                DummyMessage::class => [static function (DummyMessage $message) use (&$handled) { $handled[] = $message; }],
            ])),
        ]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1 + min($failedDeliveries, $maxRetries)));
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator($main), $locator(new MultiplierRetryStrategy($maxRetries, 0))));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener($locator($failure)));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures, &$isPoolDown, $failedDeliveries) {
            $failures[] = [RedeliveryStamp::getRetryCountFromEnvelope($event->getEnvelope()), $event->getThrowable()->getMessage()];
            $isPoolDown = \count($failures) < $failedDeliveries;
        });

        $worker = new Worker(['main' => $main], $bus, $dispatcher);
        $worker->run(['sleep' => 10000, 'time_limit' => 10]);

        $failed = iterator_to_array($failure->get(), false);
        array_map($failure->ack(...), $failed);
        $isPoolDown = false;

        return [$failures, $handled, $failed, $main, $serializer];
    }

    private function assertFailedMessageReachesTheFailureTransport(AmqpTransport $main, AmqpTransport $failure, int $maxRetries = 0, array $stamps = []): Envelope
    {
        $main->send(new Envelope(new DummyMessage('Failing'), $stamps));

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [static function () { throw new \RuntimeException('Boom.'); }],
        ]))]);
        $locator = static fn (object $service) => new class($service) implements ContainerInterface {
            public function __construct(private object $service)
            {
            }

            public function get(string $id): object
            {
                return $this->service;
            }

            public function has(string $id): bool
            {
                return 'main' === $id;
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1 + $maxRetries));
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator($main), $locator(new MultiplierRetryStrategy($maxRetries, 100))));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener($locator($failure)));

        $worker = new Worker(['main' => $main], $bus, $dispatcher);
        $worker->run(['sleep' => 10000, 'time_limit' => 10]);

        $failed = iterator_to_array($failure->get(), false);

        $this->assertCount(1, $failed, 'The failed message did not reach the failure transport.');
        $this->assertEquals(new DummyMessage('Failing'), $failed[0]->getMessage());
        $failure->ack($failed[0]);
        $this->assertSame([], iterator_to_array($main->get(), false), 'The failed message went back to its original queue.');

        return $failed[0];
    }

    private function createTransport(array $options = [], ?SerializerInterface $serializer = null): AmqpTransport
    {
        $connection = Connection::fromDsn(getenv('MESSENGER_AMQP_DSN'), $options);
        if ('' === ($options['exchange']['name'] ?? null)) {
            foreach ($connection->getQueueNames() as $queueName) {
                $connection->queue($queueName)->declareQueue();
            }
        } else {
            $connection->setup();
        }
        $connection->purgeQueues();

        return new AmqpTransport($connection, $serializer ?? new PhpSerializer());
    }

    private function waitForOutput(Process $process, string $output, $timeoutInSeconds = 10)
    {
        $timedOutTime = time() + $timeoutInSeconds;

        while (time() < $timedOutTime) {
            if (str_starts_with($process->getOutput(), $output)) {
                return;
            }

            usleep(100 * 1000); // 100ms
        }

        throw new \RuntimeException('Expected output never arrived. Got "'.$process->getOutput().'" instead.');
    }

    private function createSerializer(): SerializerInterface
    {
        return new Serializer(
            new SerializerComponent\Serializer([new ObjectNormalizer(), new ArrayDenormalizer()], ['json' => new JsonEncoder()])
        );
    }

    private function assertApproximateDuration($startTime, int $expectedDuration)
    {
        $actualDuration = microtime(true) - $startTime;

        if (method_exists($this, 'assertEqualsWithDelta')) {
            $this->assertEqualsWithDelta($expectedDuration, $actualDuration, .5, 'Duration was not within expected range');
        } else {
            $this->assertEquals($expectedDuration, $actualDuration, 'Duration was not within expected range', .5);
        }
    }

    /**
     * @return Envelope[]
     */
    private function receiveEnvelopes(ReceiverInterface $receiver, int $timeout): array
    {
        $envelopes = [];
        $startTime = microtime(true);
        while (!$envelopes && $startTime + $timeout > time()) {
            $envelopes = iterator_to_array($receiver->get());
        }

        return $envelopes;
    }

    private function receiveWithQueueName(AmqpReceiver $receiver)
    {
        // let RabbitMQ receive messages
        usleep(100 * 1000); // 100ms

        $receivedEnvelopes = [];
        foreach ($receiver->get(2) as $envelope) {
            $queueName = $envelope->last(AmqpReceivedStamp::class)->getQueueName();
            $receivedEnvelopes[$queueName] = $envelope;
            $receiver->ack($envelope);
        }

        return $receivedEnvelopes;
    }
}
