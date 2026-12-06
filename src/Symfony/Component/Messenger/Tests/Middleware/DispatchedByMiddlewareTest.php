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

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\DispatchedByMiddleware;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\DispatchedByStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Test\Middleware\MiddlewareTestCase;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\SecondMessage;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

class DispatchedByMiddlewareTest extends MiddlewareTestCase
{
    public function testTheUserOfTheTokenIsRecorded()
    {
        $envelope = new DispatchedByMiddleware($this->getTokenStorage('alice'))->handle(new Envelope(new DummyMessage('Hey')), $this->getStackMock());

        $this->assertEquals(new DispatchedByStamp('alice'), $envelope->last(DispatchedByStamp::class));
    }

    public function testTheImpersonatorIsRecorded()
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('alice', null), 'main', [], new UsernamePasswordToken(new InMemoryUser('bob', null), 'main')));

        $envelope = new DispatchedByMiddleware($tokenStorage)->handle(new Envelope(new DummyMessage('Hey')), $this->getStackMock());

        $this->assertEquals(new DispatchedByStamp('alice', 'bob'), $envelope->last(DispatchedByStamp::class));
    }

    public function testNothingIsRecordedWithoutToken()
    {
        $envelope = new Envelope(new DummyMessage('Hey'));

        $this->assertSame($envelope, new DispatchedByMiddleware(new TokenStorage())->handle($envelope, $this->getStackMock()));
    }

    public function testNothingIsRecordedWithoutUser()
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new NullToken());
        $envelope = new Envelope(new DummyMessage('Hey'));

        $this->assertSame($envelope, new DispatchedByMiddleware($tokenStorage)->handle($envelope, $this->getStackMock()));
    }

    public function testTheStampOfTheMessageIsKept()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new DispatchedByStamp('carol')]);

        $this->assertSame($envelope, new DispatchedByMiddleware($this->getTokenStorage('alice'))->handle($envelope, $this->getStackMock()));
    }

    public function testReceivedMessagesAreNotAttributed()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('async')]);

        $this->assertSame($envelope, new DispatchedByMiddleware($this->getTokenStorage('alice'))->handle($envelope, $this->getStackMock()));
    }

    public function testNestedDispatchesInheritTheAttributionOfTheHandledMessage()
    {
        $flowContext = new FlowContextMiddleware();
        $middleware = new DispatchedByMiddleware($this->getTokenStorage('alice'), $flowContext);

        $nested = $this->handleNested($middleware, $flowContext, new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('async'), new DispatchedByStamp('carol')]));

        $this->assertEquals([new DispatchedByStamp('carol')], $nested->all(DispatchedByStamp::class));
    }

    public function testNestedDispatchesAreAttributedToTheUserOfTheTokenWhenTheHandledMessageIsNotAttributed()
    {
        $flowContext = new FlowContextMiddleware();
        $middleware = new DispatchedByMiddleware($this->getTokenStorage('alice'), $flowContext);

        $nested = $this->handleNested($middleware, $flowContext, new Envelope(new DummyMessage('Hey'), [new ReceivedStamp('async')]));

        $this->assertEquals([new DispatchedByStamp('alice')], $nested->all(DispatchedByStamp::class));
    }

    public function testTheHandledEnvelopeCarriesTheAttribution()
    {
        $flowContext = new FlowContextMiddleware();
        $middleware = new DispatchedByMiddleware($this->getTokenStorage('alice'), $flowContext);
        $handled = null;

        $this->handleBoth($middleware, $flowContext, new Envelope(new DummyMessage('Hey')), static function () use ($flowContext, &$handled) {
            $handled = $flowContext->getHandledEnvelope();
        });

        $this->assertEquals(new DispatchedByStamp('alice'), $handled->last(DispatchedByStamp::class));
    }

    private function getTokenStorage(string $userIdentifier): TokenStorage
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($userIdentifier, null), 'main'));

        return $tokenStorage;
    }

    private function handleNested(DispatchedByMiddleware $middleware, FlowContextMiddleware $flowContext, Envelope $parent): Envelope
    {
        $nested = null;
        $this->handleBoth($middleware, $flowContext, $parent, function () use ($middleware, $flowContext, &$nested) {
            $nested = $this->handleBoth($middleware, $flowContext, new Envelope(new SecondMessage()), static function () {});
        });

        return $nested;
    }

    /**
     * Runs the envelope through both middleware, in the order of the default stack.
     */
    private function handleBoth(DispatchedByMiddleware $middleware, FlowContextMiddleware $flowContext, Envelope $envelope, \Closure $handler): Envelope
    {
        $next = new class($handler) implements MiddlewareInterface {
            public function __construct(
                private \Closure $handler,
            ) {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                ($this->handler)();

                return $envelope;
            }
        };

        $stack = new StackMiddleware([$middleware, $flowContext, $next]);

        return $stack->next()->handle($envelope, $stack);
    }
}
