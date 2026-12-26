<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\Idempotent;
use Symfony\Component\HttpKernel\Attribute\Serialize;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\EventListener\IdempotencyListener;
use Symfony\Component\HttpKernel\EventListener\SerializeControllerResultAttributeListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;

class IdempotencyListenerTest extends TestCase
{
    private HttpKernel $kernel;
    private int $calls = 0;

    protected function setUp(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new IdempotencyListener(new LockFactory(new InMemoryStore()), new ArrayAdapter(0, false), static fn (Request $request) => $request->attributes->get('account')));
        $this->kernel = new HttpKernel($dispatcher, new ControllerResolver());
    }

    public function testReplaysControllerResponseBeforeResponseListenersModifyIt()
    {
        $request = $this->request();
        $first = $this->kernel->handle($request);
        $first->headers->remove('Location');
        $first->setContent('changed');

        $retry = $this->request();
        $retry->headers->set('Idempotency-Key', '"a\"b";retry');
        $response = $this->kernel->handle($retry);

        self::assertSame(1, $this->calls);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('/orders/1', $response->headers->get('Location'));
        self::assertSame('order 1', $response->getContent());
    }

    #[DataProvider('invalidKeys')]
    public function testRequiresOneStructuredString(array $keys)
    {
        $request = $this->request();
        $request->headers->set('Idempotency-Key', $keys);

        $this->expectException(BadRequestHttpException::class);
        $this->kernel->handle($request);
    }

    public static function invalidKeys(): iterable
    {
        yield [[]];
        yield [['token']];
        yield [['123']];
        yield [['"unterminated']];
        yield [['"bad\escape"']];
        yield [['"a"', '"b"']];
        yield [['"a", "b"']];
        yield [["\"a\tb\""]];
        yield [['"café"']];
        yield [['"a" ;retry']];
        yield [['"a";Retry']];
        yield [['"a";retry=?2']];
        yield [['"a";bin=:A:;retry']];
        yield [['"a";label=%"%ff";retry']];
        yield [['"a";count=1234567890123456']];
        yield [['"a";text="unterminated']];
    }

    public function testParametersDoNotChangeTheKey()
    {
        $request = $this->request();
        $request->headers->set('Idempotency-Key', '"a\\\\b, c"');
        $this->kernel->handle($request);

        $retry = $this->request();
        $retry->headers->set('Idempotency-Key', ' "a\\\\b, c"; retry;v=1.5;flag=?1;at=@123;token=abc;bin=:YQ==:;label=%"%c3%a9";text="a;b" ');
        self::assertSame('order 1', $this->kernel->handle($retry)->getContent());

        $other = $this->request();
        $other->headers->set('Idempotency-Key', '"ab, c"');
        self::assertSame('order 2', $this->kernel->handle($other)->getContent());
    }

    public function testRejectsKeyReuseWithDifferentPayload()
    {
        $this->kernel->handle($this->request());

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->kernel->handle($this->request('different'));
    }

    public function testScopesKeysToTheCallerAndResource()
    {
        $this->kernel->handle($this->request());
        $other = $this->request();
        $other->attributes->set('account', 'another');
        self::assertSame('order 2', $this->kernel->handle($other)->getContent());
        self::assertSame('order 3', $this->kernel->handle($this->request(uri: '/other'))->getContent());
        self::assertSame('order 1', $this->kernel->handle($this->request())->getContent());
    }

    public function testIgnoresUnscopedRequestsAndSubRequests()
    {
        $request = $this->request();
        $request->headers->remove('Idempotency-Key');
        $this->kernel->handle($request, HttpKernelInterface::SUB_REQUEST);
        $request->attributes->remove('account');
        $this->kernel->handle($request);
        self::assertSame(2, $this->calls);
    }

    public function testConcurrentRequestConflictsAndLockIsReleasedAfterException()
    {
        $request = $this->request();
        $request->attributes->set('_controller', fn () => $this->kernel->handle($this->request()));

        try {
            $this->kernel->handle($request);
            self::fail('Concurrent request was accepted.');
        } catch (ConflictHttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }

        self::assertSame('order 1', $this->kernel->handle($this->request())->getContent());
    }

    public function testRejectsAnUnavailableRequestBody()
    {
        $request = $this->request('');
        $request->request->set('amount', 42);

        $this->expectException(BadRequestHttpException::class);
        $this->kernel->handle($request);
    }

    public function testReplaysResponseCreatedByViewListener()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new IdempotencyListener(new LockFactory(new InMemoryStore()), new ArrayAdapter()));
        $dispatcher->addSubscriber(new ControllerAttributesListener(['kernel.view' => [Serialize::class => true]]));
        $dispatcher->addSubscriber(new SerializeControllerResultAttributeListener(new Serializer([], [new JsonEncoder()])));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());

        foreach (['alice', 'alice', 'bob'] as $account) {
            $request = $this->request();
            $request->attributes->set('account', $account);
            $request->attributes->set('_controller', #[Idempotent('account'), Serialize] fn () => ['result' => (string) ++$this->calls]);
            self::assertSame('alice' === $account ? '{"result":"1"}' : '{"result":"2"}', $kernel->handle($request)->getContent());
        }
    }

    public function testMissingScopePreventsExecution()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new IdempotencyListener(new LockFactory(new InMemoryStore()), new ArrayAdapter()));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = $this->request();
        $request->attributes->set('_controller', #[Idempotent('missing')] static fn () => new Response());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('authorized caller identifier');
        $kernel->handle($request);
    }

    public function testServerErrorsAreNotReplayed()
    {
        $request = $this->request();
        $request->attributes->set('_controller', static fn () => new Response('', 503));
        self::assertSame(503, $this->kernel->handle($request)->getStatusCode());
        self::assertSame(201, $this->kernel->handle($this->request())->getStatusCode());
    }

    #[DataProvider('failedSaves')]
    public function testFailedSaveIsLoggedAndPreservesResponse(bool $throws)
    {
        $pool = $this->createStub(ArrayAdapter::class);
        $pool->method('getItem')->willReturn((new ArrayAdapter())->getItem('order'));
        if ($throws) {
            $pool->method('save')->willThrowException(new \RuntimeException('Unavailable'));
        } else {
            $pool->method('save')->willReturn(false);
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new IdempotencyListener(new LockFactory(new InMemoryStore()), $pool, static fn () => 'alice', 60, $logger));
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());

        self::assertSame(201, $kernel->handle($this->request())->getStatusCode());
    }

    public static function failedSaves(): iterable
    {
        yield [false];
        yield [true];
    }

    public function testSkipsStreamedResponses()
    {
        $request = $this->request();
        $request->attributes->set('_controller', static fn () => new StreamedResponse());
        self::assertInstanceOf(StreamedResponse::class, $this->kernel->handle($request));
        self::assertSame(201, $this->kernel->handle($this->request())->getStatusCode());
    }

    private function request(string $body = 'body', string $uri = '/orders'): Request
    {
        $request = Request::create($uri, 'POST', content: $body);
        $request->attributes->set('account', 'alice');
        $request->headers->set('Idempotency-Key', '"a\"b"');
        $request->attributes->set('_controller', fn () => new Response('order '.++$this->calls, 201, ['Location' => '/orders/'.$this->calls]));

        return $request;
    }
}
