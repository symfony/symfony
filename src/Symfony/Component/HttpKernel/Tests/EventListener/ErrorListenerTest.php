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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Log\DebugLoggerInterface;
use Symfony\Component\HttpKernel\Log\Logger as DefaultLogger;
use Symfony\Component\HttpKernel\Tests\Logger;

/**
 * @author Robert Schönthal <seroscho@googlemail.com>
 */
#[Group('time-sensitive')]
class ErrorListenerTest extends TestCase
{
    public function testConstruct()
    {
        $logger = new TestLogger();
        $l = new ErrorListener('foo', $logger);

        $_logger = new \ReflectionProperty($l::class, 'logger');
        $_controller = new \ReflectionProperty($l::class, 'controller');

        $this->assertSame($logger, $_logger->getValue($l));
        $this->assertSame('foo', $_controller->getValue($l));
    }

    #[DataProvider('provider')]
    public function testHandleWithoutLogger($event, $event2)
    {
        $initialErrorLog = ini_set('error_log', file_exists('/dev/null') ? '/dev/null' : 'nul');

        try {
            $l = new ErrorListener('foo');
            $l->logKernelException($event);
            $l->onKernelException($event);

            $this->assertEquals(new Response('foo'), $event->getResponse());

            try {
                $l->logKernelException($event2);
                $l->onKernelException($event2);
                $this->fail('RuntimeException expected');
            } catch (\RuntimeException $e) {
                $this->assertSame('bar', $e->getMessage());
                $this->assertSame('foo', $e->getPrevious()->getMessage());
            }
        } finally {
            ini_set('error_log', $initialErrorLog);
        }
    }

    #[DataProvider('provider')]
    public function testHandleWithLogger($event, $event2)
    {
        $logger = new TestLogger();

        $l = new ErrorListener('foo', $logger);
        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(new Response('foo'), $event->getResponse());

        try {
            $l->logKernelException($event2);
            $l->onKernelException($event2);
            $this->fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('bar', $e->getMessage());
            $this->assertSame('foo', $e->getPrevious()->getMessage());
        }

        $this->assertEquals(3, $logger->countErrors());
        $logs = $logger->getLogsForLevel('critical');
        $this->assertCount(3, $logs);
        $this->assertStringStartsWith('Uncaught PHP Exception Exception: "foo" at ErrorListenerTest.php line', $logs[0]);
        $this->assertStringStartsWith('Uncaught PHP Exception Exception: "foo" at ErrorListenerTest.php line', $logs[1]);
        $this->assertStringStartsWith('Exception thrown when handling an exception (RuntimeException: bar at ErrorListenerTest.php line', $logs[2]);
    }

    #[DataProvider('provideLogLevels')]
    public function testLogLevel(\Throwable $exception, string $expectedLevel, array $exceptionsMapping = [])
    {
        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger, false, $exceptionsMapping);
        $l->logKernelException(new ExceptionEvent(new TestKernel(), new Request(), HttpKernelInterface::MAIN_REQUEST, $exception));

        $this->assertCount(1, $logger->getLogsForLevel($expectedLevel));
    }

    public static function provideLogLevels(): iterable
    {
        yield '302' => [new HttpException(302), LogLevel::WARNING];
        yield '404' => [new NotFoundHttpException(), LogLevel::WARNING];
        yield '422' => [new UnprocessableEntityHttpException(), LogLevel::WARNING];
        yield '499' => [new HttpException(499), LogLevel::WARNING];
        yield '500' => [new HttpException(500), LogLevel::CRITICAL];
        yield '503' => [new ServiceUnavailableHttpException(), LogLevel::CRITICAL];
        yield 'not an HTTP exception' => [new \RuntimeException(), LogLevel::CRITICAL];
        yield '404 with configured log level' => [new NotFoundHttpException(), LogLevel::ERROR, [NotFoundHttpException::class => ['log_level' => LogLevel::ERROR, 'status_code' => null]]];
        yield '404 with log level attribute' => [new ErrorLevelNotFoundHttpException(), LogLevel::ERROR];
    }

    public function testHandleWithLoggerAndCustomConfiguration()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('bar'));
        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger, false, [
            \RuntimeException::class => [
                'log_level' => 'warning',
                'status_code' => 401,
            ],
        ]);
        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(new Response('foo', 401), $event->getResponse());

        $this->assertEquals(0, $logger->countErrors());
        $this->assertCount(0, $logger->getLogsForLevel('critical'));
        $this->assertCount(1, $logger->getLogsForLevel('warning'));
    }

    public function testHandleWithLogLevelAttribute()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new ChildOfWarningWithLogLevelAttribute());
        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger);

        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(0, $logger->countErrors());
        $this->assertCount(0, $logger->getLogsForLevel('critical'));
        $this->assertCount(1, $logger->getLogsForLevel('warning'));
    }

    public function testHandleWithLogChannel()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('bar'));

        $defaultLogger = new TestLogger();
        $channelLoger = new TestLogger();

        $l = new ErrorListener('not used', $defaultLogger, false, [
            \RuntimeException::class => [
                'log_level' => 'warning',
                'status_code' => 401,
                'log_channel' => 'channel',
            ],
            \Exception::class => [
                'log_level' => 'error',
                'status_code' => 402,
            ],
        ], ['channel' => $channelLoger]);

        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertCount(0, $defaultLogger->getLogsForLevel('error'));
        $this->assertCount(0, $defaultLogger->getLogsForLevel('warning'));
        $this->assertCount(0, $channelLoger->getLogsForLevel('error'));
        $this->assertCount(1, $channelLoger->getLogsForLevel('warning'));
    }

    public function testHandleWithLoggerChannelNotUsed()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('bar'));
        $defaultLogger = new TestLogger();
        $channelLoger = new TestLogger();
        $l = new ErrorListener('not used', $defaultLogger, false, [
            \RuntimeException::class => [
                'log_level' => 'warning',
                'status_code' => 401,
            ],
            \ErrorException::class => [
                'log_level' => 'error',
                'status_code' => 402,
                'log_channel' => 'channel',
            ],
        ], ['channel' => $channelLoger]);
        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertSame(0, $defaultLogger->countErrors());
        $this->assertCount(0, $defaultLogger->getLogsForLevel('critical'));
        $this->assertCount(1, $defaultLogger->getLogsForLevel('warning'));
        $this->assertCount(0, $channelLoger->getLogsForLevel('warning'));
        $this->assertCount(0, $channelLoger->getLogsForLevel('error'));
        $this->assertCount(0, $channelLoger->getLogsForLevel('critical'));
    }

    public function testHandleClassImplementingInterfaceWithLogLevelAttribute()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new ImplementingInterfaceWithLogLevelAttribute());
        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger);

        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(0, $logger->countErrors());
        $this->assertCount(0, $logger->getLogsForLevel('critical'));
        $this->assertCount(1, $logger->getLogsForLevel('warning'));
    }

    public function testHandleWithLogLevelAttributeAndCustomConfiguration()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new WarningWithLogLevelAttribute());
        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger, false, [
            WarningWithLogLevelAttribute::class => [
                'log_level' => 'info',
                'status_code' => 401,
            ],
        ]);
        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(0, $logger->countErrors());
        $this->assertCount(0, $logger->getLogsForLevel('warning'));
        $this->assertCount(1, $logger->getLogsForLevel('info'));
    }

    #[DataProvider('exceptionWithAttributeProvider')]
    public function testHandleHttpAttribute(\Throwable $exception, int $expectedStatusCode, array $expectedHeaders)
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
        $l = new ErrorListener('not used');
        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(new Response('foo', $expectedStatusCode, $expectedHeaders), $event->getResponse());
    }

    public function testHandleCustomConfigurationAndHttpAttribute()
    {
        $request = new Request();
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, new WithGeneralAttribute());
        $l = new ErrorListener('not used', null, false, [
            WithGeneralAttribute::class => [
                'log_level' => 'warning',
                'status_code' => 401,
            ],
        ]);
        $l->logKernelException($event);
        $l->onKernelException($event);

        $this->assertEquals(new Response('foo', 401), $event->getResponse());
    }

    #[DataProvider('provideLogLevelsForGivenStatusCode')]
    public function testLogLevelFollowsGivenStatusCode(\Throwable $exception, string $expectedLogLevel, array $exceptionsMapping = [])
    {
        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger, false, $exceptionsMapping);
        $l->logKernelException(new ExceptionEvent(new TestKernel(), new Request(), HttpKernelInterface::MAIN_REQUEST, $exception));

        $this->assertCount(1, $logger->getLogsForLevel($expectedLogLevel));
    }

    public static function provideLogLevelsForGivenStatusCode(): iterable
    {
        yield 'client error from config' => [new \RuntimeException(), LogLevel::WARNING, [\RuntimeException::class => ['log_level' => null, 'status_code' => 404]]];
        yield 'client error from attribute' => [new WithGeneralAttribute(), LogLevel::WARNING];
        yield 'server error from config' => [new NotFoundHttpException(), LogLevel::CRITICAL, [NotFoundHttpException::class => ['log_level' => null, 'status_code' => 503]]];
        yield 'log level from attribute' => [new WarningWithLogLevelAttribute(), LogLevel::WARNING, [WarningWithLogLevelAttribute::class => ['log_level' => null, 'status_code' => 503]]];
        yield 'log level from config' => [new WithGeneralAttribute(), LogLevel::NOTICE, [WithGeneralAttribute::class => ['log_level' => LogLevel::NOTICE, 'status_code' => null]]];
    }

    public function testExceptionMessageIsNotInterpolated()
    {
        $output = fopen('php://memory', 'r+');
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willThrowException(new \RuntimeException('Invalid "{exception}" in the error page.'));
        $event = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('Invalid "{exception}".'));

        $l = new ErrorListener('foo', new DefaultLogger('debug', $output));
        $l->logKernelException($event);

        try {
            $l->onKernelException($event);
            $this->fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('Invalid "{exception}" in the error page.', $e->getMessage());
        }

        rewind($output);
        $logs = stream_get_contents($output);

        $this->assertStringContainsString('Uncaught PHP Exception RuntimeException: "Invalid "{ exception }"." at ', $logs);
        $this->assertStringContainsString('Exception thrown when handling an exception (RuntimeException: Invalid "{ exception }" in the error page. at ', $logs);
        $this->assertStringNotContainsString('Stack trace:', $logs);
    }

    public static function provider()
    {
        if (!class_exists(Request::class)) {
            return [[null, null]];
        }

        $request = new Request();
        $exception = new \Exception('foo');
        $event = new ExceptionEvent(new TestKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
        $event2 = new ExceptionEvent(new TestKernelThatThrowsException(), $request, HttpKernelInterface::MAIN_REQUEST, $exception);

        return [
            [$event, $event2],
        ];
    }

    public function testLogMessagesNameAnonymousClasses()
    {
        $message = \sprintf('Cannot use "%s".', (new class extends \ArrayObject {})::class);
        $exception = new class($message) extends \RuntimeException {};
        $handlingException = new class($message) extends \LogicException {};
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willThrowException($handlingException);

        $logger = new TestLogger();
        $l = new ErrorListener('not used', $logger);
        $event = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $exception);
        $l->logKernelException($event);

        try {
            $l->onKernelException($event);
            $this->fail('LogicException expected');
        } catch (\LogicException $e) {
            $this->assertSame($handlingException, $e);
        }

        $this->assertSame([
            \sprintf('Uncaught PHP Exception RuntimeException@anonymous: "Cannot use "ArrayObject@anonymous"." at ErrorListenerTest.php line %d', $exception->getLine()),
            \sprintf('Exception thrown when handling an exception (LogicException@anonymous: Cannot use "ArrayObject@anonymous". at ErrorListenerTest.php line %d)', $handlingException->getLine()),
        ], $logger->getLogsForLevel('critical'));
    }

    public function testSubRequestFormat()
    {
        $listener = new ErrorListener('foo', new NullLogger());

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(static fn (Request $request): Response => new Response($request->getRequestFormat()));

        $request = Request::create('/');
        $request->setRequestFormat('xml');

        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \Exception('foo'));
        $listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertEquals('xml', $response->getContent());
    }

    public function testCSPHeaderIsRemoved()
    {
        $dispatcher = new EventDispatcher();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(static fn (Request $request): Response => new Response($request->getRequestFormat()));

        $listener = new ErrorListener('foo', new NullLogger(), true);

        $dispatcher->addSubscriber($listener);

        $request = Request::create('/');
        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \Exception('foo'));
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

        $response = new Response('', 200, ['content-security-policy' => "style-src 'self'"]);
        $this->assertTrue($response->headers->has('content-security-policy'));

        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $dispatcher->dispatch($event, KernelEvents::RESPONSE);

        $this->assertFalse($response->headers->has('content-security-policy'), 'CSP header has been removed');
    }

    public function testTerminating()
    {
        $listener = new ErrorListener('foo', new NullLogger());

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->never())->method('handle');

        $request = Request::create('/');

        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \Exception('foo'), true);
        $listener->onKernelException($event);
    }

    #[DataProvider('controllerProvider')]
    public function testOnControllerArguments(callable $controller)
    {
        $listener = new ErrorListener($controller, new NullLogger(), true);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request) use ($listener, $controller, $kernel) {
            $this->assertSame($controller, $request->attributes->get('_controller'));
            $arguments = (new ArgumentResolver())->getArguments($request, $controller);
            $event = new ControllerArgumentsEvent($kernel, $controller, $arguments, $request, HttpKernelInterface::SUB_REQUEST);
            $listener->onControllerArguments($event);

            return $controller(...$event->getArguments());
        });

        $event = new ExceptionEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, new \Exception('foo'));
        $listener->onKernelException($event);

        $this->assertSame('OK: foo', $event->getResponse()->getContent());
    }

    public static function controllerProvider()
    {
        yield [static fn (FlattenException $exception): Response => new Response('OK: '.$exception->getMessage())];

        yield [static function ($exception) {
            static::assertInstanceOf(FlattenException::class, $exception);

            return new Response('OK: '.$exception->getMessage());
        }];

        yield [static fn (\Throwable $exception): Response => new Response('OK: '.$exception->getMessage())];
    }

    public static function exceptionWithAttributeProvider()
    {
        yield [new WithCustomUserProvidedAttribute(), 208, ['name' => 'value']];
        yield [new WithGeneralAttribute(), 412, ['some' => 'thing']];
        yield [new ChildOfWithGeneralAttribute(), 412, ['some' => 'thing']];
        yield [new ImplementingInterfaceWithGeneralAttribute(), 412, ['some' => 'thing']];
    }
}

class TestLogger extends Logger implements DebugLoggerInterface
{
    public function countErrors(?Request $request = null): int
    {
        return \count($this->logs['critical']);
    }

    public function getLogs(?Request $request = null): array
    {
        return [];
    }
}

class TestKernel implements HttpKernelInterface
{
    public function handle(Request $request, $type = self::MAIN_REQUEST, $catch = true): Response
    {
        $e = $request->attributes->get('exception');
        if ($e instanceof HttpExceptionInterface) {
            return new Response('foo', $e->getStatusCode(), $e->getHeaders());
        }

        return new Response('foo');
    }
}

class TestKernelThatThrowsException implements HttpKernelInterface
{
    public function handle(Request $request, $type = self::MAIN_REQUEST, $catch = true): Response
    {
        throw new \RuntimeException('bar');
    }
}

#[\Attribute(\Attribute::TARGET_CLASS)]
class UserProvidedHttpStatusCodeAttribute extends WithHttpStatus
{
    public function __construct(array $headers = [])
    {
        parent::__construct(
            Response::HTTP_ALREADY_REPORTED,
            $headers
        );
    }
}

#[UserProvidedHttpStatusCodeAttribute(headers: [
    'name' => 'value',
])]
class WithCustomUserProvidedAttribute extends \Exception
{
}

#[WithHttpStatus(
    statusCode: Response::HTTP_PRECONDITION_FAILED,
    headers: [
        'some' => 'thing',
    ]
)]
class WithGeneralAttribute extends \Exception
{
}

#[WithHttpStatus(
    statusCode: Response::HTTP_PRECONDITION_FAILED,
    headers: [
        'some' => 'thing',
    ]
)]
interface InterfaceWithGeneralAttribute
{
}

class ImplementingInterfaceWithGeneralAttribute extends \Exception implements InterfaceWithGeneralAttribute
{
}

class ChildOfWithGeneralAttribute extends WithGeneralAttribute
{
}

#[WithLogLevel(LogLevel::WARNING)]
class WarningWithLogLevelAttribute extends \Exception
{
}

class ChildOfWarningWithLogLevelAttribute extends WarningWithLogLevelAttribute
{
}

#[WithLogLevel(LogLevel::WARNING)]
interface InterfaceWithLogLevelAttribute
{
}

class ImplementingInterfaceWithLogLevelAttribute extends \Exception implements InterfaceWithLogLevelAttribute
{
}

#[WithLogLevel(LogLevel::ERROR)]
class ErrorLevelNotFoundHttpException extends NotFoundHttpException
{
}
