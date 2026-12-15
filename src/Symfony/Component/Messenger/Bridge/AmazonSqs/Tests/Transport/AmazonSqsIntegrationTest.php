<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\AmazonSqs\Tests\Transport;

use AsyncAws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\AmazonSqsTransport;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

#[Group('integration')]
class AmazonSqsIntegrationTest extends TestCase
{
    public function testConnectionSendToFifoQueueAndGet()
    {
        if (!getenv('MESSENGER_SQS_FIFO_QUEUE_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_FIFO_QUEUE_DSN" environment variable is required.');
        }

        $this->execute(getenv('MESSENGER_SQS_FIFO_QUEUE_DSN'));
    }

    public function testConnectionSendAndGet()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $this->execute(getenv('MESSENGER_SQS_DSN'));
    }

    public function testConnectionSendBatchAndGet()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $this->executeBatch(getenv('MESSENGER_SQS_DSN'));
    }

    public function testConnectionSendBatchToFifoQueueAndGet()
    {
        if (!getenv('MESSENGER_SQS_FIFO_QUEUE_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_FIFO_QUEUE_DSN" environment variable is required.');
        }

        $this->executeBatch(getenv('MESSENGER_SQS_FIFO_QUEUE_DSN'));
    }

    public function testAWorkerThatStopsInTheMiddleOfABatchLeavesTheRestVisible()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $this->executeWorkerStop(getenv('MESSENGER_SQS_DSN'));
    }

    public function testAWorkerThatStopsInTheMiddleOfABatchLeavesTheRestVisibleOnAFifoQueue()
    {
        if (!getenv('MESSENGER_SQS_FIFO_QUEUE_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_FIFO_QUEUE_DSN" environment variable is required.');
        }

        $this->executeWorkerStop(getenv('MESSENGER_SQS_FIFO_QUEUE_DSN'));
    }

    public function testReleaseMakesAMessageVisibleAgain()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $dsn = getenv('MESSENGER_SQS_DSN');
        // the same visibility timeout as in the tests below: a release right after the receive goes through
        $connection = Connection::fromDsn($dsn, ['visibility_timeout' => 3, 'wait_time' => 0]);
        $connection->setup();
        $this->clearSqs($dsn);
        $otherConnection = Connection::fromDsn($dsn, ['visibility_timeout' => 30, 'wait_time' => 0]);

        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $connection->release($this->receive($connection)[0]['id']);

        $this->assertNotNull($encoded = $this->receive($otherConnection, 1.0), 'The released message should be visible again');
        $otherConnection->delete($encoded[0]['id']);
    }

    public function testReleaseLeavesAMessageThatAnotherWorkerReceivedSince()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $dsn = getenv('MESSENGER_SQS_DSN');
        // no long polling: a request left in flight would receive the message of the next test
        $connection = Connection::fromDsn($dsn, ['visibility_timeout' => 3, 'wait_time' => 0]);
        $connection->setup();
        $this->clearSqs($dsn);
        $otherConnection = Connection::fromDsn($dsn, ['visibility_timeout' => 30, 'wait_time' => 0]);

        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $this->receive($connection)[0]['id'];

        // the visibility timeout ends before the first worker is done with the message
        $otherId = $this->receive($otherConnection, 5.0)[0]['id'];
        $connection->release($id);

        $this->assertNull($this->receive(Connection::fromDsn($dsn, ['wait_time' => 0]), 1.0), 'The message received by the other worker should stay hidden');
        $otherConnection->delete($otherId);
    }

    public function testReleaseLeavesAMessageThatWasKeptAlive()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $dsn = getenv('MESSENGER_SQS_DSN');
        $connection = Connection::fromDsn($dsn, ['visibility_timeout' => 30, 'wait_time' => 0]);
        $connection->setup();
        $this->clearSqs($dsn);

        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $this->receive($connection)[0]['id'];
        $connection->keepalive($id);
        $connection->release($id);

        $this->assertNull($this->receive(Connection::fromDsn($dsn, ['wait_time' => 0]), 1.0), 'The message kept alive should stay hidden');
        $connection->delete($id);
    }

    public function testReleaseOfADeletedMessageDoesNothing()
    {
        if (!getenv('MESSENGER_SQS_DSN')) {
            $this->markTestSkipped('The "MESSENGER_SQS_DSN" environment variable is required.');
        }

        $dsn = getenv('MESSENGER_SQS_DSN');
        $connection = Connection::fromDsn($dsn, ['visibility_timeout' => 30, 'wait_time' => 0]);
        $connection->setup();
        $this->clearSqs($dsn);

        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);
        $id = $this->receive($connection)[0]['id'];
        $connection->delete($id);
        $connection->release($id);

        $this->assertSame(0, $connection->getMessageCount());
    }

    private function executeWorkerStop(string $dsn): void
    {
        $connection = Connection::fromDsn($dsn, ['visibility_timeout' => 30]);
        $connection->setup();
        $this->clearSqs($dsn);

        $transport = new class($connection, new PhpSerializer()) extends AmazonSqsTransport {
            public array $fetched = [];

            public function get(): iterable
            {
                $envelopes = [...parent::get(...\func_get_args())];
                if ($envelopes) {
                    $this->fetched[] = \count($envelopes);
                }

                return $envelopes;
            }
        };
        $messages = ['first', 'second', 'third'];
        foreach ($messages as $message) {
            $transport->send(new Envelope(new DummyMessage($message)));
        }
        $handled = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled) {
            $handled[] = $event->getEnvelope()->getMessage()->getMessage();
        });

        // what "messenger:consume --fetch-size=2 --limit=1" runs: the worker handles one message, another one waits for its turn, the last one stays in the buffer of the connection
        (new Worker(['sqs' => $transport], new MessageBus(), $dispatcher))->run(['sleep' => 0, 'fetch_size' => 2]);

        $this->assertSame([2], $transport->fetched, 'The worker should have fetched two messages at once');
        $this->assertCount(1, $handled);
        if (str_ends_with($dsn, '.fifo') || str_contains($dsn, '.fifo?')) {
            $this->assertSame(['first'], $handled);
        }

        $otherConnection = Connection::fromDsn($dsn, ['visibility_timeout' => 30, 'wait_time' => 0]);
        $bodies = [];
        $startedAt = microtime(true);
        while (\count($bodies) < 2 && microtime(true) - $startedAt < 2.0) {
            foreach ($otherConnection->get(2) ?? [] as $encoded) {
                $bodies[] = (new PhpSerializer())->decode($encoded)->getMessage()->getMessage();
                $otherConnection->delete($encoded['id']);
            }
        }

        // a standard queue delivers in any order
        sort($bodies);
        $this->assertSame(array_values(array_diff($messages, $handled)), $bodies, 'The messages the worker did not handle should be visible again');
        $this->assertNull($this->receive($otherConnection), 'Each message should be delivered once');
    }

    private function receive(Connection $connection, float $timeout = 1.0): ?array
    {
        $startedAt = microtime(true);
        while (null === $encoded = $connection->get()) {
            if (microtime(true) - $startedAt >= $timeout) {
                return null;
            }
            usleep(5000);
        }

        return $encoded;
    }

    private function execute(string $dsn): void
    {
        $connection = Connection::fromDsn($dsn, ['visibility_timeout' => 1]);
        $connection->setup();
        $this->clearSqs($dsn);

        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class, DummyMessage::class => 'special']);
        $messageSentAt = microtime(true);
        $this->assertSame(1, $connection->getMessageCount());

        $wait = 0;
        while ((null === $encoded = $connection->get()) && $wait++ < 200) {
            usleep(5000);
        }

        $this->assertEquals('{"message": "Hi"}', $encoded[0]['body']);
        $this->assertEquals(['type' => DummyMessage::class, DummyMessage::class => 'special'], $encoded[0]['headers']);

        $this->waitUntilElapsed(seconds: 1.0, since: $messageSentAt);
        $connection->keepalive($encoded[0]['id']);
        $this->waitUntilElapsed(seconds: 2.0, since: $messageSentAt);
        $this->assertSame(0, $connection->getMessageCount(), 'The queue should be empty since visibility timeout was extended');
        $connection->delete($encoded[0]['id']);
    }

    private function executeBatch(string $dsn): void
    {
        $connection = Connection::fromDsn($dsn);
        $connection->setup();
        $this->clearSqs($dsn);

        $messages = [];
        for ($i = 0; $i < 12; ++$i) {
            $messages[] = ['{"message": "Hi '.$i.'"}', ['type' => DummyMessage::class, DummyMessage::class => 'special']];
        }

        $this->assertSame([], $connection->sendBatch($messages));
        $this->assertSame(12, $connection->getMessageCount());

        $bodies = [];
        $wait = 0;
        while (\count($bodies) < 12 && $wait++ < 200) {
            foreach ($connection->get() ?? [] as $encoded) {
                $this->assertEquals(['type' => DummyMessage::class, DummyMessage::class => 'special'], $encoded['headers']);
                $bodies[] = $encoded['body'];
                $connection->delete($encoded['id']);
            }
        }

        if (!str_ends_with($dsn, '.fifo') && !str_contains($dsn, '.fifo?')) {
            sort($bodies, \SORT_NATURAL);
        }

        $this->assertSame(array_column($messages, 0), $bodies);
    }

    private function waitUntilElapsed(float $seconds, float $since): void
    {
        $waitTime = $seconds - (microtime(true) - $since);
        if ($waitTime > 0) {
            usleep((int) ($waitTime * 1e6));
        }
    }

    private function clearSqs(string $dsn): void
    {
        $url = parse_url($dsn);
        $client = new SqsClient(['endpoint' => "http://{$url['host']}:{$url['port']}"]);
        $client->purgeQueue([
            'QueueUrl' => $client->getQueueUrl(['QueueName' => ltrim($url['path'], '/')])->getQueueUrl(),
        ]);
    }
}
