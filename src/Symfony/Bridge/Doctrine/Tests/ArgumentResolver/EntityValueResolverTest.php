<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\ArgumentResolver;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\ArgumentResolver\EntityValueResolver;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Doctrine\Attribute\MapEntityContext;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

class EntityValueResolverTest extends TestCase
{
    public function testResolveWithoutClass()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $argument = new ArgumentMetadata('arg', null, false, false, null);

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    public function testResolveWithoutAttribute()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry, null, new MapEntity(disabled: true));

        $request = new Request();
        $argument = $this->createArgument();

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    public function testResolveWithoutManager()
    {
        $registry = $this->createRegistry(null);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $argument = $this->createArgument();

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    public function testResolveWithNoIdAndDataOptional()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $argument = $this->createArgument(null, new MapEntity(), 'arg', true);

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage('Cannot find mapping for "stdClass": declare one using either the #[MapEntity] attribute or mapped route parameters.');

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    public function testResolveWithStripNulls()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('arg', null);
        $argument = $this->createArgument('stdClass', new MapEntity(mapping: ['arg'], stripNull: true), 'arg', true);

        $manager->expects($this->never())
            ->method('getClassMetadata');

        $manager->expects($this->never())
            ->method('getRepository');

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage('Cannot find mapping for "stdClass": declare one using either the #[MapEntity] attribute or mapped route parameters.');

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    #[DataProvider('idsProvider')]
    public function testResolveWithId(string|int $id)
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('id', $id);

        $argument = $this->createArgument('stdClass', new MapEntity(id: 'id'));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with($id)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->assertSame([$object], $resolver->resolve($request, $argument));
    }

    #[DataProvider('idsProvider')]
    public function testResolveWithIdAndTypeAlias(string|int $id)
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver(
            $registry,
            null,
            new MapEntity(),
            // Using \Throwable because it is an interface
            ['Throwable' => 'stdClass'],
        );

        $request = new Request();
        $request->attributes->set('id', $id);

        $argument = $this->createArgument('Throwable', $mapEntity = new MapEntity(id: 'id'));

        $repository = $this->getMockBuilder(ObjectRepository::class)->getMock();
        $repository->expects($this->once())
            ->method('find')
            ->with($id)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->assertSame([$object], $resolver->resolve($request, $argument));
        // Ensure the original MapEntity object was not updated
        $this->assertNull($mapEntity->class);
    }

    public function testResolveWithNullId()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('id', null);

        $argument = $this->createArgument(isNullable: true, entity: new MapEntity(id: 'id'));

        $this->assertSame([null], $resolver->resolve($request, $argument));
    }

    public function testResolveWithArrayIdNullValue()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('nullValue', null);

        $argument = $this->createArgument(entity: new MapEntity(id: ['nullValue']), isNullable: true);

        $this->assertSame([null], $resolver->resolve($request, $argument));
    }

    public function testResolveWithArrayIdArrayValue()
    {
        $manager = $this->getMockBuilder(ObjectManager::class)->getMock();
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('id', ['id' => [1, 2]]);

        $argument = $this->createArgument(isNullable: true);

        $manager->expects($this->never())->method('getRepository');

        $this->assertSame([null], $resolver->resolve($request, $argument));
    }

    public function testResolveWithCompositeIdArrayValue()
    {
        $manager = $this->getMockBuilder(ObjectManager::class)->getMock();
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('foo', 1);
        $request->attributes->set('bar', [1, 2]);

        $argument = $this->createArgument(entity: new MapEntity(id: ['foo', 'bar']));

        $manager->expects($this->never())->method('getRepository');

        $this->expectException(NotFoundHttpException::class);

        $resolver->resolve($request, $argument);
    }

    public function testResolveWithConversionFailedException()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('id', 'test');

        $argument = $this->createArgument('stdClass', new MapEntity(id: 'id', message: 'Test'));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with('test')
            ->willThrowException(new ConversionException());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Test');

        $resolver->resolve($request, $argument);
    }

    #[DataProvider('provideInvalidValueSqlStates')]
    public function testResolveWithIdRejectedByTheDatabase(string $sqlState)
    {
        $repository = $this->createStub(ObjectRepository::class);
        $repository->method('find')->willThrowException($this->createDriverException($sqlState));

        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getRepository')->willReturn($repository);

        $request = new Request();
        $request->attributes->set('id', '4397945181');

        $this->expectException(NotFoundHttpException::class);

        (new EntityValueResolver($this->createRegistry($manager)))->resolve($request, $this->createArgument('stdClass'));
    }

    #[DataProvider('provideInvalidValueSqlStates')]
    public function testResolveWithCriteriaRejectedByTheDatabase(string $sqlState)
    {
        $repository = $this->createStub(ObjectRepository::class);
        $repository->method('findOneBy')->willThrowException($this->createDriverException($sqlState));

        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getRepository')->willReturn($repository);

        $request = new Request();
        $request->attributes->set('number', '4397945181');

        $this->expectException(NotFoundHttpException::class);

        (new EntityValueResolver($this->createRegistry($manager)))->resolve($request, $this->createArgument('stdClass', new MapEntity(mapping: ['number' => 'number'])));
    }

    #[DataProvider('provideInvalidValueSqlStates')]
    public function testResolveArrayWithCriteriaRejectedByTheDatabase(string $sqlState)
    {
        $repository = $this->createStub(ObjectRepository::class);
        $repository->method('findBy')->willThrowException($this->createDriverException($sqlState));

        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getRepository')->willReturn($repository);

        $request = new Request();
        $request->attributes->set('number', '4397945181');

        $this->assertSame([[]], (new EntityValueResolver($this->createRegistry($manager)))->resolve($request, $this->createArgument('array', new MapEntity(class: \stdClass::class, mapping: ['number' => 'number']))));
    }

    public static function provideInvalidValueSqlStates(): iterable
    {
        yield 'numeric value out of range' => ['22003'];
        yield 'invalid text representation' => ['22P02'];
    }

    public function testResolveRethrowsOtherDriverExceptions()
    {
        $repository = $this->createStub(ObjectRepository::class);
        $repository->method('find')->willThrowException($exception = $this->createDriverException('42P01'));

        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getRepository')->willReturn($repository);

        $request = new Request();
        $request->attributes->set('id', '1');

        $this->expectExceptionObject($exception);

        (new EntityValueResolver($this->createRegistry($manager)))->resolve($request, $this->createArgument('stdClass'));
    }

    public function testUsedProperIdentifier()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('id', 1);
        $request->attributes->set('entity_id', null);
        $request->attributes->set('arg', null);

        $argument = $this->createArgument('stdClass', new MapEntity(id: 'entity_id'), 'arg', true);

        $this->assertSame([null], $resolver->resolve($request, $argument));
    }

    public static function idsProvider(): iterable
    {
        yield [1];
        yield [0];
        yield ['foo'];
    }

    public function testResolveGuessOptional()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('guess', null);

        $argument = $this->createArgument('stdClass', new MapEntity(), 'arg', true);

        $manager->expects($this->never())->method('getClassMetadata');
        $manager->expects($this->never())->method('getRepository');

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage('Cannot find mapping for "stdClass": declare one using either the #[MapEntity] attribute or mapped route parameters.');

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    public function testResolveWithMappingAndExclude()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('foo', 1);
        $request->attributes->set('bar', 2);

        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(mapping: ['foo' => 'Foo'], exclude: ['bar'])
        );

        $manager->expects($this->never())
            ->method('getClassMetadata');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['Foo' => 1])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->assertSame([$object], $resolver->resolve($request, $argument));
    }

    public function testResolveWithExplicitMappingTakesPrecedenceOverRouteMapping()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('post', 'abc');
        $request->attributes->set('_route_mapping', ['ref' => 'post']);

        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(mapping: ['post' => 'reference']),
            'post'
        );

        $manager->expects($this->never())
            ->method('getClassMetadata');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['reference' => 'abc'])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->assertSame([$object], $resolver->resolve($request, $argument));
    }

    public function testResolveWithRouteMapping()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('conference', 'vienna-2024');
        $request->attributes->set('article', ['title' => 'foo']);
        $request->attributes->set('_route_mapping', ['slug' => 'conference']);

        $argument1 = $this->createArgument('Conference', new MapEntity('Conference'), 'conference');
        $argument2 = $this->createArgument('Article', new MapEntity('Article'), 'article');

        $manager->expects($this->never())
            ->method('getClassMetadata');

        $conference = new \stdClass();
        $article = new \stdClass();

        $repository = $this->createStub(ObjectRepository::class);
        $repository
            ->method('findOneBy')
            ->willReturnCallback(static fn ($v) => match ($v) {
                ['slug' => 'vienna-2024'] => $conference,
                ['title' => 'foo'] => $article,
            });

        $manager
            ->method('getRepository')
            ->willReturn($repository);

        $this->assertSame([$conference], $resolver->resolve($request, $argument1));
        $this->assertSame([$article], $resolver->resolve($request, $argument2));
    }

    public function testExceptionWithExpressionIfNoLanguageAvailable()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: 'repository.find(id)'),
            'arg1'
        );

        $this->expectException(\LogicException::class);

        $resolver->resolve($request, $argument);
    }

    public function testExpressionFailureReturns404()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $language = $this->createMock(ExpressionLanguage::class);
        $resolver = new EntityValueResolver($registry, $language);

        $this->expectException(NotFoundHttpException::class);

        $request = new Request();
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: 'repository.someMethod()'),
            'arg1'
        );

        $repository = $this->createMock(ObjectRepository::class);
        // find should not be attempted on this repository as a fallback
        $repository->expects($this->never())
            ->method('find');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $language->expects($this->once())
            ->method('evaluate')
            ->willReturn(null);

        $resolver->resolve($request, $argument);
    }

    public function testExpressionMapsToArgument()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $language = $this->createMock(ExpressionLanguage::class);
        $resolver = new EntityValueResolver($registry, $language);

        $request = new Request();
        $request->attributes->set('id', 5);
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: 'repository.findOneByCustomMethod(id)'),
            'arg1'
        );

        $repository = $this->createMock(ObjectRepository::class);
        // find should not be attempted on this repository as a fallback
        $repository->expects($this->never())
            ->method('find');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $language->expects($this->once())
            ->method('evaluate')
            ->with('repository.findOneByCustomMethod(id)', [
                'repository' => $repository,
                'request' => $request,
                'id' => 5,
            ])
            ->willReturn($object = new \stdClass());

        $this->assertSame([$object], $resolver->resolve($request, $argument));
    }

    public function testExpressionMapsToIterableArgument()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $language = $this->createMock(ExpressionLanguage::class);
        $resolver = new EntityValueResolver($registry, $language);

        $request = new Request();
        $request->attributes->set('id', 5);
        $request->query->set('sort', 'ASC');
        $request->query->set('limit', 10);
        $argument = $this->createArgument(
            'iterable',
            new MapEntity(
                class: \stdClass::class,
                expr: $expr = 'repository.findBy({"author": id}, {"createdAt": request.query.get("sort", "DESC")}, request.query.getInt("limit", 10))',
            ),
            'arg1',
        );

        $repository = $this->createMock(ObjectRepository::class);
        // find should not be attempted on this repository as a fallback
        $repository->expects($this->never())
            ->method('find');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $language->expects($this->once())
            ->method('evaluate')
            ->with($expr, [
                'repository' => $repository,
                'request' => $request,
                'id' => 5,
            ])
            ->willReturn($objects = [new \stdClass(), new \stdClass()]);

        $this->assertSame([$objects], $resolver->resolve($request, $argument));
    }

    public function testExpressionSyntaxErrorThrowsException()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $language = $this->createMock(ExpressionLanguage::class);
        $resolver = new EntityValueResolver($registry, $language);

        $request = new Request();
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: 'repository.findOneByCustomMethod(id)'),
            'arg1'
        );

        $repository = $this->createMock(ObjectRepository::class);
        // find should not be attempted on this repository as a fallback
        $repository->expects($this->never())
            ->method('find');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $language->expects($this->once())
            ->method('evaluate')
            ->willThrowException(new SyntaxError('syntax error message', 10));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('syntax error message around position 10');
        $resolver->resolve($request, $argument);
    }

    public function testClosureMapsToArgument()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('id', 5);
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: static fn (Request $request, ObjectRepository $repository) => $repository->findOneBy(['id' => $request->attributes->get('id')])),
            'arg1'
        );

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->never())
            ->method('find');
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => 5])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $this->assertSame([$object], $resolver->resolve($request, $argument));
    }

    public function testClosureReceivesTheCurrentUser()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user = new InMemoryUser('john', null), 'main'));
        $resolver = new EntityValueResolver($registry, null, new MapEntity(), [], $tokenStorage);

        $argument = $this->createArgument('stdClass', new MapEntity(expr: static fn (Request $request, ObjectRepository $repository, MapEntityContext $context) => $repository->findOneBy(['owner' => $context->getUser()])), 'arg1');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['owner' => $user])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $this->assertSame([$object], $resolver->resolve(new Request(), $argument));
    }

    public function testClosureContextThrowsWithoutTokenStorage()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $argument = $this->createArgument('stdClass', new MapEntity(expr: static fn (Request $request, ObjectRepository $repository, MapEntityContext $context) => $repository->findOneBy(['owner' => $context->getUser()])), 'arg1');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->never())->method('findOneBy');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The current user is only available when resolving a controller argument with the SecurityBundle installed.');

        $resolver->resolve(new Request(), $argument);
    }

    public function testClosureContextHasNoUserWhenNotAuthenticated()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry, null, new MapEntity(), [], new TokenStorage());
        $object = new \stdClass();

        $argument = $this->createArgument('stdClass', new MapEntity(expr: static fn (Request $request, ObjectRepository $repository, MapEntityContext $context) => null === $context->getUser() ? $object : null), 'arg1');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn(self::createStub(ObjectRepository::class));

        $this->assertSame([$object], $resolver->resolve(new Request(), $argument));
    }

    public function testClosureContextReadsTheTokenOnlyWhenTheUserIsRequested()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects($this->never())->method('getToken');
        $resolver = new EntityValueResolver($registry, null, new MapEntity(), [], $tokenStorage);
        $object = new \stdClass();

        $argument = $this->createArgument('stdClass', new MapEntity(expr: static fn (Request $request, ObjectRepository $repository, MapEntityContext $context) => $object), 'arg1');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn(self::createStub(ObjectRepository::class));

        $this->assertSame([$object], $resolver->resolve(new Request(), $argument));
    }

    public function testClosureReturnsNullThrows404()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: static fn () => null),
            'arg1'
        );

        $repository = self::createStub(ObjectRepository::class);
        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $this->expectException(NotFoundHttpException::class);

        $resolver->resolve($request, $argument);
    }

    public function testClosureFailureReturns404()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $argument = $this->createArgument(
            'stdClass',
            new MapEntity(expr: static function (Request $request, ObjectRepository $repository) {
                $repository->findOneBy(['id' => $request->attributes->get('id')]);

                throw new ConversionException();
            }),
            'arg1'
        );

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => null]);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $this->expectException(NotFoundHttpException::class);

        $resolver->resolve($request, $argument);
    }

    public function testAlreadyResolved()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('arg', new \stdClass());

        $argument = $this->createArgument('stdClass', name: 'arg');

        $this->assertSame([], $resolver->resolve($request, $argument));
    }

    public function testResolveWithFindBy()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('arg1', 1);

        $argument = $this->createArgument('array', new MapEntity(class: \stdClass::class, mapping: ['arg1' => 'arg1']), 'arg1');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findBy')
            ->with(['arg1' => 1], null, null, null)
            ->willReturn([$object = new \stdClass()]);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->assertSame([[$object]], $resolver->resolve($request, $argument));
    }

    public function testResolveArrayWithRouteMapping()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $request = new Request();
        $request->attributes->set('posts', 'john');
        $request->attributes->set('_route_mapping', ['author' => 'posts']);

        $argument = $this->createArgument('array', new MapEntity(class: \stdClass::class), 'posts');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findBy')
            ->with(['author' => 'john'])
            ->willReturn($objects = [new \stdClass(), new \stdClass()]);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with('stdClass')
            ->willReturn($repository);

        $this->assertSame([$objects], $resolver->resolve($request, $argument));
    }

    public function testArrayArgumentSkipsTheIdentifierLookup()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        // without a mapping, a bare "id" route attribute wins the identifier lookup and
        // would resolve a single entity into the array-typed argument
        $request = new Request();
        $request->attributes->set('id', 7);

        $argument = $this->createArgument('array', new MapEntity(class: \stdClass::class), 'posts');

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->never())->method('find');
        $manager->method('getRepository')->willReturn($repository);

        $this->expectException(NearMissValueResolverException::class);
        $resolver->resolve($request, $argument);
    }

    private function createDriverException(string $sqlState): DriverException
    {
        return new DriverException(new class('The query failed.', $sqlState) extends AbstractException {}, null);
    }

    private function createArgument(?string $class = null, ?MapEntity $entity = null, string $name = 'arg', bool $isNullable = false): ArgumentMetadata
    {
        return new ArgumentMetadata($name, $class ?? \stdClass::class, false, false, null, $isNullable, $entity ? [$entity] : []);
    }

    private function createRegistry(?ObjectManager $manager = null): ManagerRegistry
    {
        $registry = $this->createStub(ManagerRegistry::class);

        $registry
            ->method('getManagerForClass')
            ->willReturn($manager);

        if (null === $manager) {
            $registry->method('getManager')
                ->willThrowException(new \InvalidArgumentException());
        } else {
            $registry->method('getManager')->willReturn($manager);
        }

        return $registry;
    }
}
