<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Middleware;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Attribute\ExcludeFromHistory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\History\HistoryStoreInterface;
use Symfony\Component\Messenger\Middleware\HistoryMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Test\Middleware\MiddlewareTestCase;
use Symfony\Component\Messenger\Tests\Fixtures\DummyHistoryStore;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

class HistoryMiddlewareTest extends MiddlewareTestCase
{
    private DummyHistoryStore $store;
    private MockClock $clock;
    private HistoryMiddleware $middleware;

    protected function setUp(): void
    {
        $this->store = new DummyHistoryStore();
        $this->clock = new MockClock('2026-12-07 10:00:00');
        $this->middleware = new HistoryMiddleware($this->store, new PhpSerializer(), 65536, null, $this->clock);
    }

    public function testAReceivedMessageIsRecorded()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('orders'), new BusNameStamp('command.bus'), new DelayStamp(1000)]);

        $this->middleware->handle($envelope, $this->getStackThat(function (Envelope $envelope): Envelope {
            $this->clock->sleep(0.25);

            return $envelope;
        }));

        $this->assertCount(1, $this->store->entries);
        $entry = $this->store->entries['1'];
        $this->assertSame(DummyMessage::class, $entry->messageClass);
        $this->assertSame('orders', $entry->transportName);
        $this->assertSame('2026-12-07 10:00:00', $entry->handledAt->format('Y-m-d H:i:s'));
        $this->assertSame(250, $entry->duration);
        $this->assertSame(0, $entry->retryCount);
        $this->assertNull($entry->error);
        // the message can be dispatched again on its bus, as a new message: the stamps of its delivery are not kept
        $this->assertEquals(new Envelope(new DummyMessage('Hey'), [new BusNameStamp('command.bus')]), (new PhpSerializer())->decode($entry->encodedEnvelope));
    }

    public function testAFailedAttemptIsRecordedAndItsExceptionIsThrownAgain()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('orders'), new RedeliveryStamp(2)]);
        $exception = new HandlerFailedException($envelope, [new \RuntimeException('The order does not exist.')]);

        try {
            $this->middleware->handle($envelope, $this->getThrowingStackMock($exception));
            $this->fail('The exception of the handlers must be thrown again.');
        } catch (HandlerFailedException $e) {
            $this->assertSame($exception, $e);
        }

        $entry = $this->store->entries['1'];
        $this->assertSame('RuntimeException: The order does not exist.', $entry->error);
        $this->assertSame(2, $entry->retryCount);
        $this->assertNotNull($entry->encodedEnvelope);
    }

    public function testTheMessageIsKeptAsItWasBeforeTheHandlersRan()
    {
        $message = new \stdClass();
        $message->status = 'new';

        $this->middleware->handle(new Envelope($message, [new ReceivedStamp('orders')]), $this->getStackThat(static function (Envelope $envelope): Envelope {
            $envelope->getMessage()->status = 'handled';

            return $envelope;
        }));

        $this->assertSame('new', (new PhpSerializer())->decode($this->store->entries['1']->encodedEnvelope)->getMessage()->status);
    }

    public function testADispatchedMessageIsNotRecorded()
    {
        $this->middleware->handle(new Envelope(new DummyMessage('Hey')), $this->getStackMock());

        $this->assertSame([], $this->store->entries);
    }

    public function testAMessageBufferedByABatchHandlerIsNotRecorded()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('orders')]);

        $this->middleware->handle($envelope, $this->getStackThat(static fn (Envelope $envelope): Envelope => $envelope->with(new NoAutoAckStamp(new HandlerDescriptor(static fn () => null)))));

        $this->assertSame([], $this->store->entries);
    }

    public function testTheFlushOfTheBatchHandlersIsNotRecorded()
    {
        $this->middleware->handle(new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('orders'), new FlushBatchHandlersStamp(true)]), $this->getStackMock());

        $this->assertSame([], $this->store->entries);
    }

    #[DataProvider('provideExcludedMessages')]
    public function testAnExcludedMessageIsNotRecorded(object $message)
    {
        $this->middleware->handle(new Envelope($message, [new ReceivedStamp('orders')]), $this->getStackMock());

        $this->assertSame([], $this->store->entries);
    }

    public static function provideExcludedMessages(): iterable
    {
        yield 'attribute on the class' => [new HistoryMiddlewareTestExcludedMessage()];
        yield 'attribute on the parent class' => [new HistoryMiddlewareTestChildOfExcludedMessage()];
        yield 'attribute on an interface' => [new HistoryMiddlewareTestMessageWithExcludedInterface()];
    }

    public function testAMessageLargerThanTheMaximumSizeIsRecordedWithoutItsContent()
    {
        $middleware = new HistoryMiddleware($this->store, new PhpSerializer(), 16, null, $this->clock);

        $middleware->handle(new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('orders')]), $this->getStackMock());

        $this->assertSame(DummyMessage::class, $this->store->entries['1']->messageClass);
        $this->assertNull($this->store->entries['1']->encodedEnvelope);
    }

    public function testAMessageThatCannotBeEncodedIsRecordedWithoutItsContent()
    {
        $message = new class {
        };

        $this->middleware->handle(new Envelope($message, [new ReceivedStamp('orders')]), $this->getStackMock());

        $this->assertSame($message::class, $this->store->entries['1']->messageClass);
        $this->assertNull($this->store->entries['1']->encodedEnvelope);
    }

    public function testAFailureOfTheStoreIsLoggedAndDoesNotFailTheMessage()
    {
        $store = new class implements HistoryStoreInterface {
            public function add(HistoryEntry $entry): void
            {
                throw new \RuntimeException('The database is gone.');
            }

            public function find(string $id): ?HistoryEntry
            {
                return null;
            }

            public function all(int $limit = 50, ?string $messageClass = null): iterable
            {
                return [];
            }
        };
        $logger = new HistoryMiddlewareTestLogger();
        $middleware = new HistoryMiddleware($store, new PhpSerializer(), 65536, $logger, $this->clock);
        $envelope = new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('orders')]);

        $this->assertSame($envelope, $middleware->handle($envelope, $this->getStackMock()));
        $this->assertSame(['error: The history could not record message '.DummyMessage::class.': The database is gone.'], $logger->logs);
    }

    /**
     * @param \Closure(Envelope): Envelope $handle
     */
    private function getStackThat(\Closure $handle): StackMiddleware
    {
        return new StackMiddleware(new class($handle) implements MiddlewareInterface {
            public function __construct(
                private \Closure $handle,
            ) {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                return ($this->handle)($envelope);
            }
        });
    }
}

#[ExcludeFromHistory]
class HistoryMiddlewareTestExcludedMessage
{
}

class HistoryMiddlewareTestChildOfExcludedMessage extends HistoryMiddlewareTestExcludedMessage
{
}

#[ExcludeFromHistory]
interface HistoryMiddlewareTestExcludedInterface
{
}

class HistoryMiddlewareTestMessageWithExcludedInterface implements HistoryMiddlewareTestExcludedInterface
{
}

class HistoryMiddlewareTestLogger extends AbstractLogger
{
    public array $logs = [];

    public function log($level, $message, array $context = []): void
    {
        $this->logs[] = $level.': '.strtr($message, ['{class}' => $context['class'], '{error}' => $context['error']]);
    }
}
