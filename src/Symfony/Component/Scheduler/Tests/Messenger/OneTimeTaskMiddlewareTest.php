<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\Messenger;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Test\Middleware\MiddlewareTestCase;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskMiddleware;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskStamp;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;

class OneTimeTaskMiddlewareTest extends MiddlewareTestCase
{
    private InMemoryStore $store;
    private OneTimeTaskMiddlewareTestLogger $logger;
    private OneTimeTaskMiddleware $middleware;

    protected function setUp(): void
    {
        $this->store = new InMemoryStore();
        $this->logger = new OneTimeTaskMiddlewareTestLogger();
        $this->middleware = new OneTimeTaskMiddleware($this->store, $this->logger);
    }

    public function testTheHandlersOfARedeliveredMessageAreSkippedWhenTheTaskIsDone()
    {
        $this->store->create('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());
        $envelope = new Envelope(new ServiceCallMessage('service'), [new OneTimeTaskStamp('2026-12-a'), new ReceivedStamp('async')]);

        $this->assertSame($envelope, $this->middleware->handle($envelope, $this->getStackMock(false)));
        $this->assertSame(['info: Skipping message Symfony\Component\Scheduler\Messenger\ServiceCallMessage, one-time task "2026-12-a" is done already'], $this->logger->logs);
    }

    #[DataProvider('provideStatesThatAreHandled')]
    public function testAReceivedMessageIsHandledUnlessTheTaskIsDone(?OneTimeTaskState $state)
    {
        if ($state) {
            $this->store->create('2026-12-a', $state, new \DateTimeImmutable());
        }

        $envelope = new Envelope(new ServiceCallMessage('service'), [new OneTimeTaskStamp('2026-12-a'), new ReceivedStamp('async')]);

        $this->middleware->handle($envelope, $this->getStackMock(true));

        $this->assertSame([], $this->logger->logs);
    }

    public static function provideStatesThatAreHandled(): iterable
    {
        yield 'dispatched, as when the message is redelivered while the task is running' => [OneTimeTaskState::Dispatched];
        yield 'failed, as when the message is retried from the failure transport' => [OneTimeTaskState::Failed];
        yield 'skipped' => [OneTimeTaskState::Skipped];
        yield 'no record' => [null];
    }

    public function testAMessageThatIsDispatchedIsNotSkipped()
    {
        $this->store->create('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());
        $envelope = new Envelope(new ServiceCallMessage('service'), [new OneTimeTaskStamp('2026-12-a')]);

        $this->middleware->handle($envelope, $this->getStackMock(true));

        $this->assertSame([], $this->logger->logs);
    }

    public function testOtherMessagesAreNotSkipped()
    {
        $this->store->create('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());
        $envelope = new Envelope(new ServiceCallMessage('service'), [new ReceivedStamp('async')]);

        $this->middleware->handle($envelope, $this->getStackMock(true));

        $this->assertSame([], $this->logger->logs);
    }

    public function testTheLoggerIsOptional()
    {
        $this->store->create('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());
        $envelope = new Envelope(new ServiceCallMessage('service'), [new OneTimeTaskStamp('2026-12-a'), new ReceivedStamp('async')]);

        $this->assertSame($envelope, new OneTimeTaskMiddleware($this->store)->handle($envelope, $this->getStackMock(false)));
    }
}

class OneTimeTaskMiddlewareTestLogger extends AbstractLogger
{
    /**
     * @var string[]
     */
    public array $logs = [];

    public function log($level, $message, array $context = []): void
    {
        $this->logs[] = $level.': '.strtr($message, array_combine(array_map(static fn (string $key): string => '{'.$key.'}', array_keys($context)), $context));
    }
}
