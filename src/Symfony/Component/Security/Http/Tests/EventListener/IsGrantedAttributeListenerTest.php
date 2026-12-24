<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\ExpressionLanguage;
use Symfony\Component\Security\Core\Authorization\Voter\ExpressionVoter;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\LogicException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\EventListener\IsGrantedAttributeListener;
use Symfony\Component\Security\Http\Tests\Fixtures\IsGrantedAttributeController;
use Symfony\Component\Security\Http\Tests\Fixtures\IsGrantedAttributeMethodsController;

class IsGrantedAttributeListenerTest extends TestCase
{
    public function testAttribute()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->exactly(2))
            ->method('isGranted')
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeController(), 'foo'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeController(), 'bar'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testNothingHappensWithNoConfig()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->never())
            ->method('isGranted');

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'noAttribute'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedCalledCorrectly()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('ROLE_ADMIN')
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'admin'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithBackedEnumAttribute()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with(DummyPermission::Edit)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            #[IsGranted(DummyPermission::Edit)] static fn () => null,
            [],
            new Request(),
            null
        );

        new IsGrantedAttributeListener($authChecker, null, null, true)->onKernelControllerArguments($event);
    }

    #[DataProvider('provideUnsupportedBackedEnumAttributes')]
    public function testIsGrantedWithUnsupportedBackedEnumAttribute(bool $normalize, \BackedEnum $attribute, string $message)
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->never())->method('isGranted');

        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static fn () => null, [], new Request(), null);
        $listener = new IsGrantedAttributeListener($authChecker, null, null, $normalize);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsGranted($attribute), $event));
    }

    public static function provideUnsupportedBackedEnumAttributes(): iterable
    {
        yield 'disabled' => [false, DummyPermission::Edit, 'DummyPermission::Edit" enum case cannot be used with the #[IsGranted] attribute: enable the "security.normalize_backed_enum_attributes" option'];
        yield 'int-backed' => [true, DummyIntPermission::Edit, 'DummyIntPermission::Edit" enum case cannot be used with the #[IsGranted] attribute: only string-backed enums are supported.'];
    }

    public function testIsGrantedSubjectFromArguments()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            // the subject => arg2name will eventually resolve to the 2nd argument, which has this value
            ->with('ROLE_ADMIN', 'arg2Value')
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withSubject'],
            ['arg1Value', 'arg2Value'],
            new Request(),
            null
        );

        // create metadata for 2 named args for the controller
        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedSubjectFromArgumentsWithArray()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            // the subject => arg2name will eventually resolve to the 2nd argument, which has this value
            ->with('ROLE_ADMIN', [
                'arg1Name' => 'arg1Value',
                'arg2Name' => 'arg2Value',
            ])
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withSubjectArray'],
            ['arg1Value', 'arg2Value'],
            new Request(),
            null
        );

        // create metadata for 2 named args for the controller
        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedNullSubjectFromArguments()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('ROLE_ADMIN', null)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withSubject'],
            ['arg1Value', null],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedArrayWithNullValueSubjectFromArguments()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('ROLE_ADMIN', [
                'arg1Name' => 'arg1Value',
                'arg2Name' => null,
            ])
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withSubjectArray'],
            ['arg1Value', null],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testExceptionWhenMissingSubjectAttribute()
    {
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withMissingSubject'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);

        $this->expectException(\RuntimeException::class);

        $listener->onKernelControllerArguments($event);
    }

    #[DataProvider('getAccessDeniedMessageTests')]
    public function testAccessDeniedMessages(string|Expression $attribute, string|array|null $subject, string $method, int $numOfArguments, string $expectedMessage)
    {
        $authChecker = new AuthorizationChecker(new TokenStorage(), new AccessDecisionManager((static function () use (&$authChecker) {
            yield new ExpressionVoter(new ExpressionLanguage(), null, $authChecker);
            yield new RoleVoter();
            yield new class extends Voter {
                protected function supports(string $attribute, mixed $subject): bool
                {
                    return 'POST_VIEW' === $attribute;
                }

                protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
                {
                    $vote?->addReason('Because I can 😈.');

                    return false;
                }
            };
        })()));

        $expressionLanguage = $this->createStub(ExpressionLanguage::class);
        $expressionLanguage
            ->method('evaluate')
            ->willReturn('bar');

        // avoid the error of the subject not being found in the request attributes
        $arguments = array_fill(0, $numOfArguments, 'bar');

        $listener = new IsGrantedAttributeListener($authChecker, $expressionLanguage);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), $method],
            $arguments,
            new Request(),
            null
        );

        try {
            $listener->onKernelControllerArguments($event);
            $this->fail();
        } catch (AccessDeniedException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
            $this->assertEquals([$attribute], $e->getAttributes());
            if (null !== $subject) {
                $this->assertSame($subject, $e->getSubject());
            } else {
                $this->assertNull($e->getSubject());
            }
        }
    }

    public static function getAccessDeniedMessageTests()
    {
        yield ['ROLE_ADMIN', null, 'admin', 0, 'Access Denied. The user doesn\'t have ROLE_ADMIN.'];
        yield ['ROLE_ADMIN', 'bar', 'withSubject', 2, 'Access Denied. The user doesn\'t have ROLE_ADMIN.'];
        yield ['ROLE_ADMIN', ['arg1Name' => 'bar', 'arg2Name' => 'bar'], 'withSubjectArray', 2, 'Access Denied. The user doesn\'t have ROLE_ADMIN.'];
        yield [new Expression('"ROLE_ADMIN" in role_names or is_granted("POST_VIEW", subject)'), 'bar', 'withExpressionInAttribute', 1, 'Access Denied. Because I can 😈. Expression ("ROLE_ADMIN" in role_names or is_granted("POST_VIEW", subject)) is false.'];
        yield [new Expression('user === subject'), 'bar', 'withExpressionInSubject', 1, 'Access Denied. Expression (user === subject) is false.'];
        yield [new Expression('user === subject["author"]'), ['author' => 'bar', 'alias' => 'bar'], 'withNestedExpressionInSubject', 2, 'Access Denied. Expression (user === subject["author"]) is false.'];
    }

    public function testNotFoundHttpException()
    {
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker
            ->method('isGranted')
            ->willReturn(false);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Not found');

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'notFound'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Not found');

        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithExpressionInAttribute()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with(new Expression('"ROLE_ADMIN" in role_names or is_granted("POST_VIEW", subject)'), 'postVal')
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withExpressionInAttribute'],
            ['postVal'],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithExpressionInSubject()
    {
        $request = new Request();

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with(new Expression('user === subject'), 'author')
            ->willReturn(true);

        $controllerInstance = new IsGrantedAttributeMethodsController();
        $expressionLanguage = $this->createMock(ExpressionLanguage::class);
        $expressionLanguage->expects($this->once())
            ->method('evaluate')
            ->with(new Expression('args["post"].getAuthor()'), [
                'args' => ['post' => 'postVal'],
                'request' => $request,
                'this' => $controllerInstance,
            ])
            ->willReturn('author');

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [$controllerInstance, 'withExpressionInSubject'],
            ['postVal'],
            $request,
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker, $expressionLanguage);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithNestedExpressionInSubject()
    {
        $request = new Request();

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with(new Expression('user === subject["author"]'), ['author' => 'author', 'alias' => 'arg2Val'])
            ->willReturn(true);

        $controllerInstance = new IsGrantedAttributeMethodsController();
        $expressionLanguage = $this->createMock(ExpressionLanguage::class);
        $expressionLanguage->expects($this->once())
            ->method('evaluate')
            ->with(new Expression('args["post"].getAuthor()'), [
                'args' => ['post' => 'postVal', 'arg2Name' => 'arg2Val'],
                'request' => $request,
                'this' => $controllerInstance,
            ])
            ->willReturn('author');

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [$controllerInstance, 'withNestedExpressionInSubject'],
            ['postVal', 'arg2Val'],
            $request,
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker, $expressionLanguage);
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithRequestAsSubject()
    {
        $request = new Request();

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('SOME_VOTER', $request)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withRequestAsSubject'],
            [],
            $request,
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker, new ExpressionLanguage());
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithControllerPropertyAsSubject()
    {
        $controller = [new IsGrantedAttributeMethodsController(), 'withControllerPropertyAsSubject'];

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('SOME_VOTER', 42)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker, new ExpressionLanguage());
        $listener->onKernelControllerArguments($event);
    }

    public function testIsGrantedWithNonClassController()
    {
        $controller = #[IsGranted('SOME_VOTER', new Expression('this'))] static fn () => true;
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('SOME_VOTER', null)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            [],
            new Request(),
            null,
        );

        $listener = new IsGrantedAttributeListener($authChecker, new ExpressionLanguage());
        $listener->onKernelControllerArguments($event);
    }

    #[DataProvider('provideSubjectsReadingUnmappedArguments')]
    public function testArgumentsAreMappedBeforeCheckingSubjectsThatReadThem(string $method, array $unmappedArguments, array $mappedArguments, mixed $expectedSubject)
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with($this->anything(), $expectedSubject)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), $method],
            $unmappedArguments,
            new Request(),
            null
        );

        $mappings = 0;
        $mapRequestPayload = static function (ControllerArgumentsEvent $event) use ($mappedArguments, &$mappings) {
            $event->setArguments($mappedArguments);
            ++$mappings;
        };

        $listener = new IsGrantedAttributeListener($authChecker, new ExpressionLanguage(), $mapRequestPayload);
        $listener->onKernelControllerArguments($event);

        $this->assertSame(1, $mappings);
    }

    public static function provideSubjectsReadingUnmappedArguments(): iterable
    {
        $post = new \stdClass();
        $postWithAuthor = new class {
            public function getAuthor(): string
            {
                return 'author';
            }
        };
        $files = [new \SplFileInfo('a'), new \SplFileInfo('b')];

        yield 'argument name' => ['withMappedSubject', [new MapRequestPayload()], [$post], $post];
        yield 'expression returning the argument' => ['withMappedSubjectExpression', [new MapQueryString()], [$post], $post];
        yield 'expression reading the argument' => ['withExpressionInSubject', [new MapRequestPayload()], [$postWithAuthor], 'author'];
        yield 'array' => ['withMappedSubjectArray', [new MapRequestPayload(), 'arg2Value'], [$post, 'arg2Value'], ['post' => $post, 'arg2Name' => 'arg2Value']];
        yield 'variadic' => ['withMappedVariadicSubject', [new MapUploadedFile()], $files, $files];
    }

    public function testExpressionSubjectIsLintedByTheExpressionLanguageThatEvaluatesIt()
    {
        $expressionLanguage = new class extends ExpressionLanguage {
            public array $lintedNames = [];

            public function lint(Expression|string $expression, ?array $names, int $flags = 0): void
            {
                $this->lintedNames[] = $names;

                parent::lint($expression, $names, $flags);
            }
        };

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'withMappedSubjectExpression'],
            [new MapRequestPayload()],
            new Request(),
            null
        );

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn(true);

        $listener = new IsGrantedAttributeListener($authChecker, $expressionLanguage, static fn (ControllerArgumentsEvent $event) => $event->setArguments([new \stdClass()]));
        $listener->onKernelControllerArguments($event);

        $this->assertSame([['request', 'this']], $expressionLanguage->lintedNames);
    }

    #[DataProvider('provideSubjectsNotReadingUnmappedArguments')]
    public function testArgumentsAreNotMappedForSubjectsThatDoNotReadThem(string $method, array $unmappedArguments, mixed $expectedSubject)
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with($this->anything(), $expectedSubject)
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), $method],
            $unmappedArguments,
            new Request(),
            null
        );

        $mapRequestPayload = static fn () => self::fail('The request payload must not be mapped.');

        $listener = new IsGrantedAttributeListener($authChecker, new ExpressionLanguage(), $mapRequestPayload);
        $listener->onKernelControllerArguments($event);
    }

    public static function provideSubjectsNotReadingUnmappedArguments(): iterable
    {
        yield 'no subject' => ['admin', [new MapRequestPayload()], null];
        yield 'another argument' => ['withSubject', [new MapRequestPayload(), 'arg2Value'], 'arg2Value'];
        yield 'expression not reading the arguments' => ['withControllerPropertyAsSubject', [new MapRequestPayload()], 42];
    }

    public function testHttpExceptionWithExceptionCode()
    {
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker
            ->method('isGranted')
            ->willReturn(false);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Exception Code');
        $this->expectExceptionCode(10010);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'exceptionCodeInHttpException'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Exception Code');
        $this->expectExceptionCode(10010);

        $listener->onKernelControllerArguments($event);
    }

    public function testAccessDeniedExceptionWithExceptionCode()
    {
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker
            ->method('isGranted')
            ->willReturn(false);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('Exception Code');
        $this->expectExceptionCode(10010);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'exceptionCodeInAccessDeniedException'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('Exception Code');
        $this->expectExceptionCode(10010);

        $listener->onKernelControllerArguments($event);
    }

    public function testThrowsAccessDeniedExceptionWhenMethodMatchesStringConstraint()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())->method('isGranted')->willReturn(false);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'adminWithMethodGet'],
            [],
            new Request([], [], [], [], [], ['REQUEST_METHOD' => 'GET']),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $this->expectException(AccessDeniedException::class);
        $listener->onKernelControllerArguments($event);
    }

    public function testThrowsAccessDeniedExceptionWhenMethodMatchesArrayConstraint()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())->method('isGranted')->willReturn(false);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'adminWithMethodGetAndPost'],
            [],
            new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST']),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $this->expectException(AccessDeniedException::class);
        $listener->onKernelControllerArguments($event);
    }

    public function testSkipsAuthorizationWhenMethodDoesNotMatchArrayConstraint()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->never())->method('isGranted');

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'adminWithMethodGetAndPost'],
            [],
            new Request([], [], [], [], [], ['REQUEST_METHOD' => 'PUT']),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testSkipsAuthorizationWhenMethodDoesNotMatchStringConstraint()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->never())->method('isGranted');

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'adminWithMethodGet'],
            [],
            new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST']),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testThrowsAccessDeniedExceptionWhenHeadMethodMatchesGetConstraint()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())->method('isGranted')->willReturn(false);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeMethodsController(), 'adminWithMethodGet'],
            [],
            new Request([], [], [], [], [], ['REQUEST_METHOD' => 'HEAD']),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $this->expectException(AccessDeniedException::class);
        $listener->onKernelControllerArguments($event);
    }

    public function testFiltersOnlyIsGrantedAttributesUsingInstanceof()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('ROLE_ADMIN')
            ->willReturn(true);

        $controller = [new IsGrantedAttributeMethodsController(), 'admin'];
        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            [],
            new Request(),
            null
        );

        // Inject mixed attributes: one IsGranted and one unrelated object; only IsGranted should be processed
        $event->setController($controller, property_exists(ResponseEvent::class, 'controllerMetadata') ? [
            new IsGranted('ROLE_ADMIN'),
            new \stdClass(),
        ] : [
            IsGranted::class => [new IsGranted('ROLE_ADMIN')],
            \stdClass::class => [new \stdClass()],
        ]);

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    public function testSupportsSubclassOfIsGrantedViaInstanceof()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->once())
            ->method('isGranted')
            ->with('ROLE_ADMIN')
            ->willReturn(true);

        $controller = [new IsGrantedAttributeMethodsController(), 'admin'];
        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            [],
            new Request(),
            null
        );

        $custom = new class('ROLE_ADMIN') extends IsGranted {};

        // Inject subclass instance; instanceof IsGranted should match
        $event->setController($controller, property_exists(ResponseEvent::class, 'controllerMetadata') ? [
            $custom,
        ] : [
            $custom::class => [$custom],
        ]);

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerArguments($event);
    }

    #[RequiresMethod(ControllerAttributeEvent::class, '__construct')]
    public function testonKernelControllerAttributeDelegatesControllerArgumentsEvent()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->exactly(2))
            ->method('isGranted')
            ->willReturn(true);

        $event = new ControllerArgumentsEvent(
            $this->createStub(HttpKernelInterface::class),
            [new IsGrantedAttributeController(), 'foo'],
            [],
            new Request(),
            null
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsGranted('ROLE_ADMIN'), $event));
        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsGranted('ROLE_USER'), $event));
    }

    #[RequiresMethod(ControllerAttributeEvent::class, '__construct')]
    public function testonKernelControllerAttributeIgnoresResponseEvent()
    {
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects($this->never())->method('isGranted');

        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            new Response()
        );

        $listener = new IsGrantedAttributeListener($authChecker);
        $listener->onKernelControllerAttribute(new ControllerAttributeEvent(new IsGranted('ROLE_ADMIN'), $event));
    }
}

enum DummyPermission: string
{
    case Edit = 'edit';
}

enum DummyIntPermission: int
{
    case Edit = 1;
}
