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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Exception\SignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnsignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnverifiedSignedUriException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Attribute\IsSignatureValid;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\EventListener\IsSignatureValidAttributeListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Tests\Fixtures\IsSignatureValidAttributeController;
use Symfony\Component\HttpKernel\Tests\Fixtures\IsSignatureValidAttributeMethodsController;

class IsSignatureValidAttributeListenerTest extends TestCase
{
    public function testSubscribedEvents()
    {
        $events = IsSignatureValidAttributeListener::getSubscribedEvents();

        $eventName = KernelEvents::CONTROLLER_ARGUMENTS.'.'.IsSignatureValid::class;

        $this->assertArrayHasKey($eventName, $events);
        $this->assertSame('onKernelControllerAttribute', $events[$eventName]);
    }

    public function testControllerAttributeEventValidatesSignature()
    {
        $request = new Request();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $controllerEvent = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeController(), '__invoke'],
            [],
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );

        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->with($request);

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsSignatureValid(), $controllerEvent));
    }

    public function testInvokableControllerWithValidSignature()
    {
        $request = new Request();

        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->with($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            new IsSignatureValidAttributeController(),
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testNoAttributeSkipsValidation()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->never())->method('verify');

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'noAttribute'],
            [],
            new Request(),
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testDefaultCheckRequestSucceeds()
    {
        $request = new Request();
        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->with($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withDefaultBehavior'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testCheckRequestFailsThrowsHttpException()
    {
        $request = new Request();
        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->willThrowException(new UnsignedUriException());
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withDefaultBehavior'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);

        $this->expectException(UnsignedUriException::class);
        $listener->onKernelControllerArguments($event);
    }

    public function testInvalidSignatureIsPassedToTheControllerParameterTypedToReceiveIt()
    {
        $attributesListener = new ControllerAttributesListener([KernelEvents::CONTROLLER_ARGUMENTS => [IsSignatureValid::class => true]]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new IsSignatureValidAttributeListener(new UriSigner('secret')));
        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), #[IsSignatureValid] static fn (?SignedUriException $exception = null) => null, [null], Request::create('/'), HttpKernelInterface::MAIN_REQUEST);

        $attributesListener->beforeController($event, KernelEvents::CONTROLLER_ARGUMENTS, $dispatcher);

        $this->assertInstanceOf(UnsignedUriException::class, $event->getArguments()[0]);
    }

    public function testMultipleAttributesAllValid()
    {
        $request = new Request();

        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->exactly(2))->method('verify')->with($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withMultiple'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testValidationWithStringMethod()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST']);

        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->with($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withPostOnly'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testValidationWithArrayMethods()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST']);

        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->with($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withGetAndPost'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testValidationAppliedForHeadMethodWhenGetIsConfigured()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'HEAD']);

        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->once())->method('verify')->with($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withGetAndPost'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    public function testValidationSkippedForNonMatchingMethod()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'GET']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $signer = $this->createMock(UriSigner::class);
        $signer->expects($this->never())->method('verify');

        $event = new ControllerArgumentsEvent(
            $kernel,
            [new IsSignatureValidAttributeMethodsController(), 'withPostOnly'],
            [],
            $request,
            null
        );

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerArguments($event);
    }

    #[DataProvider('provideVersions')]
    public function testVersionIsVerified(string|Expression|\Closure $version)
    {
        $signer = new UriSigner('secret');
        $listener = new IsSignatureValidAttributeListener($signer, new ExpressionLanguage());
        $attribute = new IsSignatureValid(version: $version);

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, $this->createSignedRequestEvent($signer, 'jane@example.com')));

        $this->expectException(UnverifiedSignedUriException::class);

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, $this->createSignedRequestEvent($signer, 'john@example.com')));
    }

    public static function provideVersions(): iterable
    {
        yield 'string' => ['jane@example.com'];
        yield 'expression' => [new Expression('args["email"]')];
        yield 'closure' => [static fn (array $args, Request $request) => $args['email']];
    }

    public function testUriSignedWithoutVersionIsRejectedWhenOneIsExpected()
    {
        $signer = new UriSigner('secret');
        $listener = new IsSignatureValidAttributeListener($signer);

        $this->expectException(UnverifiedSignedUriException::class);

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsSignatureValid(version: ''), $this->createSignedRequestEvent($signer, null)));
    }

    #[TestWith(['null', 'null'])]
    #[TestWith(['42', 'int'])]
    public function testVersionMustEvaluateToAString(string $expression, string $type)
    {
        $signer = new UriSigner('secret');
        $listener = new IsSignatureValidAttributeListener($signer, new ExpressionLanguage());

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage(\sprintf('The value of the "$version" option of the "%s" attribute must evaluate to a string, "%s" given.', IsSignatureValid::class, $type));

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsSignatureValid(version: new Expression($expression)), $this->createSignedRequestEvent($signer, null)));
    }

    public function testVersionIsNotEvaluatedForOtherMethods()
    {
        $signer = new UriSigner('secret');
        $evaluated = false;
        $attribute = new IsSignatureValid('POST', static function () use (&$evaluated) { $evaluated = true; });

        $listener = new IsSignatureValidAttributeListener($signer);
        $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, $this->createSignedRequestEvent($signer, null)));

        $this->assertFalse($evaluated);
    }

    private function createSignedRequestEvent(UriSigner $signer, ?string $version): ControllerArgumentsEvent
    {
        $request = Request::create($signer->sign('https://example.com/verify', new \DateTimeImmutable('+1 hour'), $version));

        return new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static fn (string $email) => null, ['jane@example.com'], $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
