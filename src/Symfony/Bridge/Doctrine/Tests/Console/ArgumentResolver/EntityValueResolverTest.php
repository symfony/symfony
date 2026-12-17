<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\Console\ArgumentResolver;

use Doctrine\DBAL\Types\ConversionException;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\ArgumentResolver\Console\EntityValueResolver;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Doctrine\Attribute\MapEntityContext;
use Symfony\Component\Console\ArgumentResolver\Exception\NearMissValueResolverException;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\ValueResolverInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

class EntityValueResolverTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!interface_exists(ValueResolverInterface::class)) {
            self::markTestSkipped('Requires symfony/console >= 8.1');
        }
    }

    public function testResolveWithoutArgumentAttribute()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        // Without #[Argument] attribute, resolver should return []
        $member = $this->createMember('entity', \stdClass::class, new MapEntity(), withArgument: false);

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveDisabledArgument()
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects($this->never())->method('getManagerForClass');
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(disabled: true));

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveDisabledOption()
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects($this->never())->method('getManagerForClass');
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['--entity' => 1], new InputDefinition([
            new InputOption('entity', null, InputOption::VALUE_REQUIRED),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(disabled: true), asOption: true);

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveDisabledByDefault()
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects($this->never())->method('getManagerForClass');
        $resolver = new EntityValueResolver($registry, null, new MapEntity(disabled: true));

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $member = $this->createMember('entity', \stdClass::class);

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveWithoutManager()
    {
        $registry = $this->createRegistry(null);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity());

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveWithNoIdAndDataOptional()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput([], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(), nullable: true);

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage('Cannot find mapping for "stdClass"');

        iterator_to_array($resolver->resolve('entity', $input, $member));
    }

    public function testResolveById()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity());

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveByIdWithCustomName()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['user-id' => 5], new InputDefinition([
            new InputArgument('user-id'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(5)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(id: 'userId'));

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveByMapping()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['name' => 'foo'], new InputDefinition([
            new InputArgument('name'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['name' => 'foo'])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(mapping: ['name']));

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveNotFoundThrowsException()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn(null);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"stdClass" object not found');

        iterator_to_array($resolver->resolve('entity', $input, $member));
    }

    public function testResolveNotFoundReturnsNullWhenNullable()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn(null);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(), nullable: true);

        $this->assertSame([null], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveWithExpression()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $language = $this->createMock(ExpressionLanguage::class);
        $resolver = new EntityValueResolver($registry, $language);

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->never())
            ->method('find');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $language->expects($this->once())
            ->method('evaluate')
            ->with('repository.findOneByCustomMethod(entity)', [
                'repository' => $repository,
                'input' => $input,
                'entity' => 1,
            ])
            ->willReturn($object = new \stdClass());

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(expr: 'repository.findOneByCustomMethod(entity)'));

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveWithStripNull()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => null], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(mapping: ['entity'], stripNull: true), nullable: true);

        $manager->expects($this->never())
            ->method('getClassMetadata');

        $manager->expects($this->never())
            ->method('getRepository');

        $this->expectException(NearMissValueResolverException::class);

        iterator_to_array($resolver->resolve('entity', $input, $member));
    }

    public function testAlreadyResolved()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $object = new \stdClass();
        $input = new ArrayInput(['entity' => $object], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity());

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    #[TestWith([[12]])]
    #[TestWith([['foo']])]
    #[TestWith([[1, 2, 3, 4]])]
    #[TestWith([['foo', 'bar', 'baz']])]
    public function testResolveWithFindBy(array $commandArg)
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['entity' => $commandArg], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $expectedResult = array_fill(0, \count($commandArg), new \stdClass());

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findBy')
            ->with(['entity' => $commandArg], null, null, null)
            ->willReturn($expectedResult);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', 'array', new MapEntity(class: \stdClass::class, mapping: ['entity']));

        $this->assertSame([$expectedResult], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testArrayArgumentSkipsTheIdentifierLookup(bool $asOption)
    {
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects($this->never())->method('getRepository');
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        if ($asOption) {
            $input = new ArrayInput(['--id' => 7], new InputDefinition([
                new InputOption('id', null, InputOption::VALUE_REQUIRED),
                new InputOption('posts', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
            ]));
        } else {
            $input = new ArrayInput(['id' => 7], new InputDefinition([
                new InputArgument('id'),
                new InputArgument('posts', InputArgument::IS_ARRAY),
            ]));
        }

        $member = $this->createMember('posts', 'array', new MapEntity(class: \stdClass::class, id: 'id'), asOption: $asOption);

        $this->expectException(NearMissValueResolverException::class);

        iterator_to_array($resolver->resolve('posts', $input, $member));
    }

    public function testResolveWithClosure()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry, null, new MapEntity(expr: static fn (InputInterface $input, ObjectRepository $repository) => $repository->findOneBy(['id' => $input->getArgument('entity')])));

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->never())
            ->method('find');
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => 1])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveWithClosureThrowsWhenReadingTheCurrentUser()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry, null, new MapEntity(expr: static fn (InputInterface $input, ObjectRepository $repository, MapEntityContext $context) => $repository->findOneBy(['owner' => $context->getUser()])));

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->never())->method('findOneBy');

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class);

        $this->expectException(\LogicException::class);

        iterator_to_array($resolver->resolve('entity', $input, $member));
    }

    public function testResolveWithClosureFailureThrowsException()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry, null, new MapEntity(expr: static function (InputInterface $input, ObjectRepository $repository) {
            $repository->findOneBy(['id' => $input->getArgument('entity')]);

            throw new ConversionException();
        }));

        $input = new ArrayInput(['entity' => 1], new InputDefinition([
            new InputArgument('entity'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => 1]);

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class);

        $this->expectException(RuntimeException::class);

        iterator_to_array($resolver->resolve('entity', $input, $member));
    }

    public function testResolveByIdFromOption()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['--entity' => 1], new InputDefinition([
            new InputOption('entity', null, InputOption::VALUE_REQUIRED),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(1)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(), asOption: true);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveByIdFromOptionWithCustomName()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['--user-id' => 5], new InputDefinition([
            new InputOption('user-id', null, InputOption::VALUE_REQUIRED),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(5)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(id: 'userId'), asOption: true);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveByMappingFromOption()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['--name' => 'foo'], new InputDefinition([
            new InputOption('name', null, InputOption::VALUE_REQUIRED),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['name' => 'foo'])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(mapping: ['name']), asOption: true);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveOptionAlreadyResolved()
    {
        $manager = $this->createStub(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $object = new \stdClass();
        $input = new ArrayInput(['--entity' => $object], new InputDefinition([
            new InputOption('entity', null, InputOption::VALUE_REQUIRED),
        ]));

        $member = $this->createMember('entity', \stdClass::class, new MapEntity(), asOption: true);

        $this->assertSame([], iterator_to_array($resolver->resolve('entity', $input, $member)));
    }

    public function testResolveByIdFromArgumentWithCustomInputName()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['id' => 1, 'post-id' => 7], new InputDefinition([
            new InputArgument('id'),
            new InputArgument('post-id'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(7)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $command = new class {
            public function __invoke(#[Argument] string $id, #[Argument(name: 'post-id')] \stdClass $post)
            {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[1]);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('post', $input, $member)));
    }

    public function testResolveByIdFromOptionWithCustomInputName()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['--post-id' => 7], new InputDefinition([
            new InputOption('post-id', null, InputOption::VALUE_REQUIRED),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(7)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $command = new class {
            public function __invoke(#[Option(name: 'post-id')] ?\stdClass $post = null)
            {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[0]);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('post', $input, $member)));
    }

    public function testResolveArgumentByIdFromOption()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['--post-id' => 7], new InputDefinition([
            new InputOption('post-id', null, InputOption::VALUE_REQUIRED),
            new InputArgument('post'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('find')
            ->with(7)
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $command = new class {
            public function __invoke(#[Option] ?string $postId = null, #[Argument] #[MapEntity(id: 'postId')] ?\stdClass $post = null)
            {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[1]);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('post', $input, $member)));
    }

    public function testResolveArgumentByMappingFromArgumentAndOption()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['post' => 'foo', '--id' => 8], new InputDefinition([
            new InputOption('id', null, InputOption::VALUE_REQUIRED),
            new InputArgument('post'),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['name' => 'foo', 'id' => 8])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $command = new class {
            public function __invoke(#[Option] ?string $id = null, #[Argument] #[MapEntity(mapping: ['post' => 'name', 'id' => 'id'])] ?\stdClass $post = null)
            {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[1]);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('post', $input, $member)));
    }

    public function testResolveOptionByMappingFromArgument()
    {
        $manager = $this->createMock(ObjectManager::class);
        $registry = $this->createRegistry($manager);
        $resolver = new EntityValueResolver($registry);

        $input = new ArrayInput(['name' => 'foo'], new InputDefinition([
            new InputArgument('name'),
            new InputOption('post', null, InputOption::VALUE_REQUIRED),
        ]));

        $repository = $this->createMock(ObjectRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['name' => 'foo'])
            ->willReturn($object = new \stdClass());

        $manager->expects($this->once())
            ->method('getRepository')
            ->with(\stdClass::class)
            ->willReturn($repository);

        $command = new class {
            public function __invoke(#[Argument] string $name, #[Option] #[MapEntity(mapping: ['name'])] ?\stdClass $post = null)
            {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[1]);

        $this->assertSame([$object], iterator_to_array($resolver->resolve('post', $input, $member)));
    }

    public function testResolveByMappingPrefersInputsOfTheSameKind()
    {
        $repository = $this->createStub(ObjectRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): object => (object) $criteria);
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getRepository')->willReturn($repository);
        $resolver = new EntityValueResolver($this->createRegistry($manager));

        $input = new ArrayInput(['name' => 'argument', '--name' => 'option'], new InputDefinition([
            new InputArgument('name'),
            new InputArgument('from-argument'),
            new InputOption('name', null, InputOption::VALUE_REQUIRED),
            new InputOption('from-option', null, InputOption::VALUE_REQUIRED),
        ]));

        $command = new class {
            public function __invoke(#[Argument] #[MapEntity(mapping: ['name'])] \stdClass $fromArgument, #[Option] #[MapEntity(mapping: ['name'])] ?\stdClass $fromOption = null)
            {
            }
        };
        [$fromArgument, $fromOption] = (new \ReflectionMethod($command, '__invoke'))->getParameters();

        $this->assertEquals([(object) ['name' => 'argument']], iterator_to_array($resolver->resolve('fromArgument', $input, new ReflectionMember($fromArgument))));
        $this->assertEquals([(object) ['name' => 'option']], iterator_to_array($resolver->resolve('fromOption', $input, new ReflectionMember($fromOption))));
    }

    private function createMember(string $name, string $type, ?MapEntity $entity = null, bool $nullable = false, bool $withArgument = true, bool $asOption = false): ReflectionMember
    {
        $nullablePrefix = $nullable || $asOption ? '?' : '';
        if ($asOption) {
            $inputAttribute = '#[\\Symfony\\Component\\Console\\Attribute\\Option]';
            $defaultSuffix = ' = null';
        } else {
            $inputAttribute = $withArgument ? '#[\\Symfony\\Component\\Console\\Attribute\\Argument]' : '';
            $defaultSuffix = '';
        }
        $mapEntityAttribute = $entity ? \sprintf('#[\\Symfony\\Bridge\\Doctrine\\Attribute\\MapEntity(%s)]', $this->mapEntityToString($entity)) : '';

        $command = eval(\sprintf('return new class {
            public function __invoke(
                %s
                %s
                %s%s $%s%s
            ) {}
        };', $inputAttribute, $mapEntityAttribute, $nullablePrefix, $type, $name, $defaultSuffix));

        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];

        return new ReflectionMember($parameter);
    }

    private function mapEntityToString(MapEntity $entity): string
    {
        $parts = [];

        if ($entity->disabled) {
            $parts[] = 'disabled: true';
        }

        if (null !== $entity->class) {
            $parts[] = \sprintf('class: %s', var_export($entity->class, true));
        }
        if (null !== $entity->id) {
            $parts[] = \sprintf('id: %s', var_export($entity->id, true));
        }
        if (null !== $entity->mapping) {
            $parts[] = \sprintf('mapping: %s', var_export($entity->mapping, true));
        }
        if (false !== $entity->stripNull) {
            $parts[] = 'stripNull: true';
        }
        if (null !== $entity->expr) {
            $parts[] = \sprintf('expr: %s', var_export($entity->expr, true));
        }

        return implode(', ', $parts);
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
