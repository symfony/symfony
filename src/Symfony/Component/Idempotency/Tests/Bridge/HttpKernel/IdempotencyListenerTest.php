<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Tests\Bridge\HttpKernel;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Idempotency\Bridge\HttpKernel\IdempotencyListener;
use Symfony\Component\Idempotency\Bridge\HttpKernel\Idempotent;
use Symfony\Component\Idempotency\Bridge\Messenger\IdempotentHandler;
use Symfony\Component\Idempotency\Idempotency;
use Symfony\Component\Idempotency\IdempotencyKey;
use Symfony\Component\Idempotency\Storage\InMemoryStorage;

final class IdempotencyListenerTest extends TestCase
{
    private HttpKernel $kernel;
    private Idempotency $guard;
    private int $calls = 0;

    protected function setUp(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, new IdempotencyListener(
            $this->guard = new Idempotency(new InMemoryStorage()),
            static fn (Request $request, string $operation, string $key) => new IdempotencyKey($request->attributes->get('tenant').':'.$operation, $key),
            static fn (Request $request) => $request->getContent(),
        ));
        $this->kernel = new HttpKernel($dispatcher, new ControllerResolver());
    }

    public function testReplayIsScopedAndConflictingInputIsRejected()
    {
        $this->assertSame('{"id":1}', $this->send());
        $this->assertSame('{"id":1}', $this->send(key: 'order'));
        $this->assertSame('{"id":2}', $this->send('other'));
        $this->assertSame(2, $this->calls);

        $this->expectException(ConflictHttpException::class);
        $this->send(body: '{"amount":2}');
    }

    public function testMessageCanRecoverAResultFromHttp()
    {
        $handler = new IdempotentHandler(
            $this->guard,
            static fn () => self::fail('The controller already charged the order.'),
            static fn (\stdClass $message) => new IdempotencyKey('acme:charge', $message->attempt),
            static fn (\stdClass $message) => $message->body,
        );

        $this->assertSame('{"id":1}', $this->send());
        $this->assertSame(['id' => 1], $handler((object) ['attempt' => 'order', 'body' => '{"amount":1}']));
    }

    public function testMissingKey()
    {
        $this->expectException(BadRequestHttpException::class);
        $this->send(key: null);
    }

    public function testUnmarkedController()
    {
        $request = Request::create('/');
        $request->attributes->set('_controller', static fn () => new JsonResponse('ok'));
        $this->assertSame('"ok"', $this->kernel->handle($request, catch: false)->getContent());
    }

    private function send(string $tenant = 'acme', string $body = '{"amount":1}', ?string $key = 'order'): string
    {
        $request = Request::create('/', 'POST', content: $body);
        if (null !== $key) {
            $request->headers->set('Idempotency-Key', $key);
        }
        $request->attributes->set('tenant', $tenant);
        $request->attributes->set('_controller', #[Idempotent('charge')] fn (): array => ['id' => ++$this->calls]);

        return $this->kernel->handle($request, catch: false)->getContent();
    }
}
