<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Tests\Bridge\Messenger;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Idempotency\Bridge\Messenger\IdempotentHandler;
use Symfony\Component\Idempotency\Exception\IdempotencyConflictException;
use Symfony\Component\Idempotency\Exception\UnknownOutcomeException;
use Symfony\Component\Idempotency\Idempotency;
use Symfony\Component\Idempotency\IdempotencyKey;
use Symfony\Component\Idempotency\Storage\InMemoryStorage;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final class IdempotentHandlerTest extends TestCase
{
    public function testRedeliveryUsesBusinessKeyAndRejectsChangedInputs()
    {
        $calls = 0;
        $bus = $this->createBus(static function () use (&$calls) {
            return ++$calls;
        });
        $message = (object) ['attempt' => 'order', 'amount' => '42'];
        $this->assertSame(1, $bus->dispatch($message)->last(HandledStamp::class)->getResult());
        $this->assertSame(1, $bus->dispatch(clone $message)->last(HandledStamp::class)->getResult());

        $message->amount = '43';
        try {
            $bus->dispatch($message);
            $this->fail();
        } catch (HandlerFailedException $e) {
            $this->assertInstanceOf(UnrecoverableMessageHandlingException::class, $e->getPrevious());
            $this->assertInstanceOf(IdempotencyConflictException::class, $e->getPrevious()->getPrevious());
        }
        $this->assertSame(1, $calls);
    }

    public function testUncertainOutcomeStopsRedelivery()
    {
        $calls = 0;
        $failure = new \RuntimeException('Lost receipt.');
        $bus = $this->createBus(static function () use (&$calls, $failure) {
            ++$calls;
            throw $failure;
        });
        $message = (object) ['attempt' => 'order', 'amount' => '42'];
        try {
            $bus->dispatch($message);
            $this->fail();
        } catch (HandlerFailedException $e) {
            $this->assertSame($failure, $e->getPrevious());
        }

        try {
            $bus->dispatch(clone $message);
            $this->fail();
        } catch (HandlerFailedException $e) {
            $this->assertInstanceOf(UnrecoverableMessageHandlingException::class, $e->getPrevious());
            $this->assertInstanceOf(UnknownOutcomeException::class, $e->getPrevious()->getPrevious());
        }
        $this->assertSame(1, $calls);
    }

    private function createBus(\Closure $handler): MessageBus
    {
        $decorator = new IdempotentHandler(
            new Idempotency(new InMemoryStorage()),
            $handler,
            static fn (\stdClass $message) => new IdempotencyKey('tenant:charge', $message->attempt),
            static fn (\stdClass $message) => $message->amount,
        );

        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([\stdClass::class => [$decorator]]))]);
    }
}
