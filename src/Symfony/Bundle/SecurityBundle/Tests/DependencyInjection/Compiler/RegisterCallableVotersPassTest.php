<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Compiler\RegisterCallableVotersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Core\Attribute\AsVoter;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\CallableVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class RegisterCallableVotersPassTest extends TestCase
{
    public function testRegistersAVoterPerTaggedMethod()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_VIEW', 'POST_EDIT'], 'method' => 'post', 'priority' => 10])
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'nullablePost', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertFalse($container->getDefinition('rules')->hasTag('.security.callable_voter'));

        $voter = $container->getDefinition('.security.voter.rules.post');
        $this->assertSame(CallableVoter::class, $voter->getClass());
        $this->assertSame([['priority' => 10]], $voter->getTag('security.voter'));

        $callable = $voter->getArgument(0);
        $this->assertInstanceOf(Definition::class, $callable);
        $this->assertSame([\Closure::class, 'fromCallable'], $callable->getFactory());
        $this->assertEquals([[new Reference('rules'), 'post']], $callable->getArguments());
        $this->assertTrue($callable->isLazy());

        $this->assertSame(['subject'], $voter->getArgument(1));
        $this->assertSame(['POST_VIEW', 'POST_EDIT'], $voter->getArgument(2));
        $this->assertSame([RegisterCallableVotersPassTest_Post::class], $voter->getArgument(3));
        $this->assertSame(RegisterCallableVotersPassTest_Rules::class.'::post', $voter->getArgument(4));

        $other = $container->getDefinition('.security.voter.rules.nullablePost');
        $this->assertSame(CallableVoter::class, $other->getClass());
        $this->assertSame([['priority' => 0]], $other->getTag('security.voter'));
    }

    public function testRegisteredVoterCallsTheTaggedMethodOnlyWhenItVotes()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);
        $container->getDefinition('.security.voter.rules.published')->setPublic(true);
        $container->compile();

        RegisterCallableVotersPassTest_Rules::$instances = 0;
        $voter = $container->get('.security.voter.rules.published');

        $this->assertSame(0, RegisterCallableVotersPassTest_Rules::$instances, 'The service declaring the method is built only when the voter calls it.');
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), new \stdClass(), ['POST_EDIT']));
        $this->assertSame(0, RegisterCallableVotersPassTest_Rules::$instances, 'A subject the voter does not vote on does not build the service.');

        $vote = new Vote();
        $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), new RegisterCallableVotersPassTest_Post(true), ['POST_EDIT'], $vote));
        $this->assertSame(['POST_EDIT is denied on a published post.'], $vote->reasons);
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), new RegisterCallableVotersPassTest_Post(), ['POST_EDIT']));
        $this->assertSame(1, RegisterCallableVotersPassTest_Rules::$instances);
        $this->assertSame(RegisterCallableVotersPassTest_Rules::class.'::published', (string) $voter);
    }

    public function testCallsAStaticMethodWithoutBuildingTheService()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'staticRule', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $callable = $container->getDefinition('.security.voter.rules.staticRule')->getArgument(0);
        $this->assertSame([[RegisterCallableVotersPassTest_Rules::class, 'staticRule']], $callable->getArguments());
        $this->assertFalse($callable->isLazy());

        $container->getDefinition('.security.voter.rules.staticRule')->setPublic(true);
        $container->compile();

        RegisterCallableVotersPassTest_Rules::$instances = 0;
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $container->get('.security.voter.rules.staticRule')->vote(new NullToken(), new RegisterCallableVotersPassTest_Post(), ['POST_EDIT']));
        $this->assertSame(0, RegisterCallableVotersPassTest_Rules::$instances);
    }

    public function testCallsTheDecoratorOfTheService()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->register('rules.explained', RegisterCallableVotersPassTest_ExplainedRules::class)
            ->setDecoratedService('rules')
            ->setArguments([new Reference('.inner')]);

        (new RegisterCallableVotersPass())->process($container);
        $container->getDefinition('.security.voter.rules.published')->setPublic(true);
        $container->compile();

        $vote = new Vote();
        $this->assertSame(VoterInterface::ACCESS_DENIED, $container->get('.security.voter.rules.published')->vote(new NullToken(), new RegisterCallableVotersPassTest_Post(true), ['POST_EDIT'], $vote));
        $this->assertSame(['Voted by the decorator.', 'POST_EDIT is denied on a published post.'], $vote->reasons);
    }

    public function testADecoratorDoesNotRegisterAgainTheVotersOfTheServiceItDecorates()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->register('rules.explained', RegisterCallableVotersPassTest_ExplainedRules::class)
            ->setDecoratedService('rules');
        // autoconfiguration tags the methods a decorator inherits
        $container->register('rules.extended', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->setDecoratedService('rules.explained')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0])
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'archived', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertTrue($container->hasDefinition('.security.voter.rules.published'));
        $this->assertFalse($container->hasDefinition('.security.voter.rules.extended.published'));
        $this->assertTrue($container->hasDefinition('.security.voter.rules.extended.archived'), 'A method only the decorator declares is a voter.');
        $this->assertFalse($container->getDefinition('rules.extended')->hasTag('.security.callable_voter'));
    }

    public static function provideDecoratorsOfAnAlias(): iterable
    {
        yield 'an alias' => ['post_rules', 'post_rules'];
        yield 'an alias of an alias' => ['app.post_rules', 'app.post_rules'];
        yield 'a decorator of an alias' => ['rules.explained', 'post_rules'];
    }

    #[DataProvider('provideDecoratorsOfAnAlias')]
    public function testThrowsWhenTheDecoratorOfAnAliasRepeatsARule(string $decoratedId, string $alias)
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->setAlias('post_rules', 'rules');
        $container->setAlias('app.post_rules', 'post_rules');
        $container->register('rules.explained', RegisterCallableVotersPassTest_ExplainedRules::class)
            ->setDecoratedService('post_rules');
        $container->register('rules.extended', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->setDecoratedService($decoratedId)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The voter "%s::published()" repeats a rule of "%s" but decorates it through the alias "%s": the rule would still be called on the service "rules", without its decorator. Decorate the service instead of its alias.', RegisterCallableVotersPassTest_ExtendedRules::class, RegisterCallableVotersPassTest_Rules::class, $alias));

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testTheDecoratorOfAnAliasCanDeclareItsOwnRules()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->setAlias('post_rules', 'rules');
        $container->register('rules.extended', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->setDecoratedService('post_rules')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'archived', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertSame(['.security.voter.rules.published', '.security.voter.rules.extended.archived'], array_keys($container->findTaggedServiceIds('security.voter')));
    }

    public function testADecoratorKeepsTheSecurityAttributesThatOnlyItDeclares()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->register('rules.extended', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->setDecoratedService('rules')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT', 'POST_DELETE'], 'method' => 'published', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertSame(['POST_EDIT'], $container->getDefinition('.security.voter.rules.published')->getArgument(2));
        $this->assertSame(['POST_DELETE'], $container->getDefinition('.security.voter.rules.extended.published')->getArgument(2));
    }

    public function testADecoratorOnlyKeepsTheSecurityAttributesThatNoDecoratedServiceDeclares()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_VIEW'], 'method' => 'published', 'priority' => 0]);
        $container->register('decorator', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->setDecoratedService('rules')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->register('outer_decorator', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->setDecoratedService('decorator')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_VIEW', 'POST_EDIT', 'POST_DELETE'], 'method' => 'published', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertSame(['POST_DELETE'], $container->getDefinition('.security.voter.outer_decorator.published')->getArgument(2));
    }

    public function testRegistersTheRulesOfADecoratorWhoseServiceIsMissing()
    {
        $container = new ContainerBuilder();
        $container->register('decorator', RegisterCallableVotersPassTest_Rules::class)
            ->setDecoratedService('missing', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertTrue($container->hasDefinition('.security.voter.decorator.published'));
    }

    public static function provideRulesADecoratorDeclaresDifferently(): iterable
    {
        yield 'other subjects' => ['subject', 0];
        yield 'another parameter' => ['parameter', 0];
        yield 'another order of the parameters' => ['order', 0];
        yield 'another priority' => ['same', 10];
    }

    #[DataProvider('provideRulesADecoratorDeclaresDifferently')]
    public function testThrowsWhenADecoratorDeclaresARuleDifferently(string $method, int $priority)
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_DecoratedRules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => $method, 'priority' => 0]);
        $container->register('decorator', RegisterCallableVotersPassTest_RedeclaringRules::class)
            ->setDecoratedService('rules')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT', 'POST_DELETE'], 'method' => $method, 'priority' => $priority]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The voter "%s::%s()" decorates "%s::%2$s()" but declares "POST_EDIT" with other parameters, subject types or priority: declare the same ones, or remove "#[AsVoter]" from the decorator.', RegisterCallableVotersPassTest_RedeclaringRules::class, $method, RegisterCallableVotersPassTest_DecoratedRules::class));

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testThrowsWhenADecoratorRedeclaresAStaticRule()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_DecoratedRules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'staticRule', 'priority' => 0]);
        $container->register('decorator', RegisterCallableVotersPassTest_RedeclaringRules::class)
            ->setDecoratedService('rules')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'staticRule', 'priority' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The voter "%s::staticRule()" cannot decorate "%s::staticRule()": a static method is called on the class that declares it, not on its decorator.', RegisterCallableVotersPassTest_RedeclaringRules::class, RegisterCallableVotersPassTest_DecoratedRules::class));

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testADecoratorCanRepeatARule()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_DecoratedRules::class);
        $container->register('decorator', RegisterCallableVotersPassTest_RedeclaringRules::class)->setDecoratedService('rules');
        $container->register('inheriting', RegisterCallableVotersPassTest_InheritingRules::class)->setDecoratedService('rules');

        foreach (['same', 'union'] as $method) {
            foreach (['rules', 'decorator', 'inheriting'] as $id) {
                $container->getDefinition($id)->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => $method, 'priority' => 0]);
            }
        }
        foreach (['rules', 'inheriting'] as $id) {
            $container->getDefinition($id)->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'staticRule', 'priority' => 0]);
        }

        (new RegisterCallableVotersPass())->process($container);

        $this->assertSame(['.security.voter.rules.same', '.security.voter.rules.union', '.security.voter.rules.staticRule'], array_keys($container->findTaggedServiceIds('security.voter')));
    }

    public function testFailsToDumpTheContainerWhenTheDecoratorOfTheServiceDoesNotHaveTheMethod()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'published', 'priority' => 0]);
        $container->register('rules.unrelated', RegisterCallableVotersPassTest_UnrelatedDecorator::class)
            ->setDecoratedService('rules');

        (new RegisterCallableVotersPass())->process($container);
        $container->getDefinition('.security.voter.rules.published')->setPublic(true);
        $container->compile();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('method "%s::published()" does not exist.', RegisterCallableVotersPassTest_UnrelatedDecorator::class));

        (new PhpDumper($container))->dump();
    }

    public function testThrowsOnAServiceThatIsAlreadyAVoter()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('security.voter')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'post', 'priority' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Cannot use "#[AsVoter]" on "%s": the service "rules" is already a voter. To set its priority, use "#[AsTaggedItem]".', RegisterCallableVotersPassTest_Rules::class));

        (new RegisterCallableVotersPass())->process($container);
    }

    public static function provideAttributesItCannotHonor(): iterable
    {
        yield 'a protected method' => [RegisterCallableVotersPassTest_ProtectedRule::class, \sprintf('The "#[AsVoter]" attribute cannot be used on the non-public method "%s::isArchived()".', RegisterCallableVotersPassTest_ProtectedRule::class)];
        yield 'a private method of a parent class' => [RegisterCallableVotersPassTest_ChildOfPrivateRule::class, \sprintf('The "#[AsVoter]" attribute cannot be used on the non-public method "%s::isHidden()".', RegisterCallableVotersPassTest_PrivateRule::class)];
        yield 'an overridden method' => [RegisterCallableVotersPassTest_OverridingRules::class, \sprintf('The "#[AsVoter]" attribute of "%s::isArchived()" is not inherited by "%s::isArchived()", which overrides it: repeat it there.', RegisterCallableVotersPassTest_MarkedRules::class, RegisterCallableVotersPassTest_OverridingRules::class)];
        yield 'an interface method' => [RegisterCallableVotersPassTest_LockedRule::class, \sprintf('The "#[AsVoter]" attribute cannot be used on the "interface" method "%s::isLocked()": declare it on its implementation "%s::isLocked()" instead.', RegisterCallableVotersPassTest_LockRule::class, RegisterCallableVotersPassTest_LockedRule::class)];
        yield 'an abstract method' => [RegisterCallableVotersPassTest_ArchivedRule::class, \sprintf('The "#[AsVoter]" attribute cannot be used on the "abstract" method "%s::isArchived()": declare it on its implementation "%s::isArchived()" instead.', RegisterCallableVotersPassTest_AbstractRule::class, RegisterCallableVotersPassTest_ArchivedRule::class)];
    }

    public static function provideTypesWhoseAttributeIsNotInherited(): iterable
    {
        yield 'a concrete class' => [RegisterCallableVotersPassTest_ChildOfInvokableRule::class, RegisterCallableVotersPassTest_MarkedInvokableRule::class];
        yield 'an interface' => [RegisterCallableVotersPassTest_InvokableRuleImplementation::class, RegisterCallableVotersPassTest_InvokableRuleInterface::class];
        yield 'an abstract class' => [RegisterCallableVotersPassTest_ChildOfAbstractInvokableRule::class, RegisterCallableVotersPassTest_AbstractInvokableRule::class];
    }

    #[DataProvider('provideTypesWhoseAttributeIsNotInherited')]
    public function testThrowsOnATypeWhoseAttributeIsNotInherited(string $class, string $type)
    {
        $container = new ContainerBuilder();
        $container->register('rule', $class)->setAutoconfigured(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "#[AsVoter]" attribute of "%s" is not inherited: declare it on "%s" instead.', $type, $class));

        (new RegisterCallableVotersPass())->process($container);
    }

    #[DataProvider('provideAttributesItCannotHonor')]
    public function testThrowsOnAnAttributeItCannotHonor(string $class, string $message)
    {
        $container = new ContainerBuilder();
        $container->register('rules', $class)->setAutoconfigured(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testIgnoresTheAttributesOfServicesThatDoNotReadThem()
    {
        $container = new ContainerBuilder();
        $container->register('not_autoconfigured', RegisterCallableVotersPassTest_ProtectedRule::class);
        $container->register('ignoring_attributes', RegisterCallableVotersPassTest_ProtectedRule::class)->setAutoconfigured(true)->addTag('container.ignore_attributes');
        $container->register('abstract', RegisterCallableVotersPassTest_ProtectedRule::class)->setAutoconfigured(true)->setAbstract(true);
        $container->register('redeclared', RegisterCallableVotersPassTest_RedeclaredRule::class)->setAutoconfigured(true);
        $container->register('redeclared_on_class', RegisterCallableVotersPassTest_RedeclaredInvokableRule::class)->setAutoconfigured(true);
        $container->register('redeclared_on_method', RegisterCallableVotersPassTest_RedeclaredInvokeMethod::class)->setAutoconfigured(true);

        $this->expectNotToPerformAssertions();

        (new RegisterCallableVotersPass())->process($container);
    }

    public static function provideDecoratorsWithoutTheAttribute(): iterable
    {
        yield 'overriding a method' => [RegisterCallableVotersPassTest_MarkedRules::class, RegisterCallableVotersPassTest_OverridingRules::class, 'isArchived'];
        yield 'extending an invokable class' => [RegisterCallableVotersPassTest_MarkedInvokableRule::class, RegisterCallableVotersPassTest_ChildOfInvokableRule::class, '__invoke'];
        yield 'implementing an abstract method' => [RegisterCallableVotersPassTest_RedeclaredAbstractRule::class, RegisterCallableVotersPassTest_ArchivedRule::class, 'isArchived'];
    }

    #[DataProvider('provideDecoratorsWithoutTheAttribute')]
    public function testADecoratorDoesNotHaveToRepeatTheAttributeOfItsParent(string $class, string $decorator, string $method)
    {
        $container = new ContainerBuilder();
        $container->register('rules', $class)
            ->setAutoconfigured(true)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => $method, 'priority' => 0]);
        $container->register('decorator', $decorator)->setAutoconfigured(true)->setDecoratedService('rules');

        (new RegisterCallableVotersPass())->process($container);

        $this->assertSame(['.security.voter.rules.'.$method], array_keys($container->findTaggedServiceIds('security.voter')));
    }

    public function testThrowsWhenTheDecoratorOfAnAliasOverridesARuleWithoutTheAttribute()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_MarkedRules::class)
            ->setAutoconfigured(true)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'isArchived', 'priority' => 0]);
        $container->setAlias('post_rules', 'rules');
        $container->register('decorator', RegisterCallableVotersPassTest_OverridingRules::class)->setAutoconfigured(true)->setDecoratedService('post_rules');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('which overrides it: repeat it there.');

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testThrowsOnAClassThatDoesNotExist()
    {
        $container = new ContainerBuilder();
        $container->register('rules', 'App\MissingRules')
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'post', 'priority' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Class "App\MissingRules" used for service "rules" cannot be found.');

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testCallsAnInheritedStaticMethodOnTheClassOfTheService()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_ExtendedRules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'lateStaticRule', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);
        $container->getDefinition('.security.voter.rules.lateStaticRule')->setPublic(true);
        $container->compile();

        $voter = $container->get('.security.voter.rules.lateStaticRule');
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), null, ['POST_EDIT']));
        $this->assertSame(RegisterCallableVotersPassTest_ExtendedRules::class.'::lateStaticRule', (string) $voter);
    }

    public function testThrowsOnAVoterDeclaredTwice()
    {
        $container = new ContainerBuilder();
        $container->register('rule', RegisterCallableVotersPassTest_InvokableRule::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_VIEW'], 'method' => '__invoke', 'priority' => 0])
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => '__invoke', 'priority' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The voter "%s::__invoke()" is declared twice. Mark it with "#[AsVoter]" once: on a class, the attribute declares the "__invoke()" method.', RegisterCallableVotersPassTest_InvokableRule::class));

        (new RegisterCallableVotersPass())->process($container);
    }

    public static function provideInvalidAttributes(): iterable
    {
        yield 'no attributes' => [[]];
        yield 'an empty list' => [['attributes' => []]];
        yield 'an attribute that is not a string' => [['attributes' => ['POST_EDIT', 1]]];
        yield 'an empty attribute' => [['attributes' => ['POST_EDIT', '']]];
        yield 'a map' => [['attributes' => ['edit' => 'POST_EDIT']]];
    }

    #[DataProvider('provideInvalidAttributes')]
    public function testThrowsOnSecurityAttributesItCannotVoteOn(array $tag)
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', $tag + ['method' => 'post', 'priority' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "attributes" of the voter "%s::post()" must be a non-empty string or a non-empty list of non-empty strings.', RegisterCallableVotersPassTest_Rules::class));

        (new RegisterCallableVotersPass())->process($container);
    }

    public function testRegistersAnInvokableClass()
    {
        $container = new ContainerBuilder();
        $container->register('rule', RegisterCallableVotersPassTest_InvokableRule::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => '__invoke', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $voter = $container->getDefinition('.security.voter.rule.__invoke');
        $this->assertEquals([[new Reference('rule'), '__invoke']], $voter->getArgument(0)->getArguments());
        $this->assertSame(['subject', 'token'], $voter->getArgument(1));
        $this->assertSame([RegisterCallableVotersPassTest_Post::class], $voter->getArgument(3));
        $this->assertSame(RegisterCallableVotersPassTest_InvokableRule::class.'::__invoke', $voter->getArgument(4));
    }

    public static function provideParameters(): iterable
    {
        yield 'no parameter' => ['none', [], null];
        yield 'the subject alone' => ['post', ['subject'], [RegisterCallableVotersPassTest_Post::class]];
        yield 'the token alone, voting on all subjects' => ['tokenOnly', ['token'], null];
        yield 'the token before the subject' => ['tokenThenPost', ['token', 'subject'], [RegisterCallableVotersPassTest_Post::class]];
        yield 'the vote before the subject' => ['voteThenPost', ['vote', 'subject'], [RegisterCallableVotersPassTest_Post::class]];
        yield 'everything' => ['everything', ['attribute', 'subject', 'token', 'vote'], [RegisterCallableVotersPassTest_Post::class]];
        yield 'a mixed attribute' => ['mixedAttribute', ['attribute'], null];
        yield 'an untyped attribute and subject' => ['untypedAttribute', ['attribute', 'subject'], null];
    }

    #[DataProvider('provideParameters')]
    public function testResolvesWhatEachParameterReceives(string $method, array $expectedArguments, ?array $expectedSubjectTypes)
    {
        $voter = $this->processMethod($method);

        $this->assertSame($expectedArguments, $voter->getArgument(1));
        $this->assertSame($expectedSubjectTypes, $voter->getArgument(3));
    }

    public static function provideSubjectTypes(): iterable
    {
        yield 'all types for an untyped subject' => ['untyped', null];
        yield 'all types for mixed' => ['mixed', null];
        yield 'a class' => ['post', [RegisterCallableVotersPassTest_Post::class]];
        yield 'a nullable class' => ['nullablePost', [RegisterCallableVotersPassTest_Post::class, 'null']];
        yield 'a union' => ['union', [RegisterCallableVotersPassTest_Post::class, RegisterCallableVotersPassTest_Comment::class, 'null']];
        yield 'a builtin type' => ['builtin', ['int']];
        yield 'an int for a float, as PHP passes it' => ['float', ['float', 'int', 'null']];
        yield 'a float and an int' => ['number', ['int', 'float']];
        yield 'an interface' => ['interface', [\Countable::class]];
        yield 'other builtin types' => ['builtins', ['array', 'string', 'bool']];
        yield 'null alone' => ['null', ['null']];
        yield 'object' => ['object', ['object']];
    }

    #[DataProvider('provideSubjectTypes')]
    public function testDeducesTheSubjectTypesFromTheSubjectParameter(string $method, ?array $expected)
    {
        $this->assertSame($expected, $this->processMethod($method)->getArgument(3));
    }

    public function testResolvesSelfAndParentSubjectTypes()
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_CommentRules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'selfType', 'priority' => 0])
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'parentType', 'priority' => 0])
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'traitSelfType', 'priority' => 0])
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => 'traitParentType', 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        $this->assertSame([RegisterCallableVotersPassTest_CommentRules::class, 'null'], $container->getDefinition('.security.voter.rules.selfType')->getArgument(3));
        $this->assertSame([RegisterCallableVotersPassTest_Comment::class], $container->getDefinition('.security.voter.rules.parentType')->getArgument(3));
        $this->assertSame([RegisterCallableVotersPassTest_CommentRules::class], $container->getDefinition('.security.voter.rules.traitSelfType')->getArgument(3));
        $this->assertSame([RegisterCallableVotersPassTest_Comment::class], $container->getDefinition('.security.voter.rules.traitParentType')->getArgument(3));
    }

    public static function provideReturnTypes(): iterable
    {
        yield 'none' => ['returnsUntyped'];
        yield 'mixed' => ['returnsMixed'];
        yield 'null' => ['returnsNull'];
    }

    #[DataProvider('provideReturnTypes')]
    public function testAcceptsTheReturnTypesOfAVote(string $method)
    {
        $this->assertSame(CallableVoter::class, $this->processMethod($method)->getClass());
    }

    public static function provideInvalidSignatures(): iterable
    {
        yield 'an intersection' => ['intersection', 'Cannot deduce the subjects voted on by "%s::intersection()" from the type of its parameter "$subject"'];
        yield 'iterable' => ['iterable', 'Cannot deduce the subjects voted on by "%s::iterable()" from the type of its parameter "$subject"'];
        yield 'a class that does not exist' => ['missingClass', 'The type "Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Compiler\Post" of the parameter "$post" of the voter "%s::missingClass()" is not a class or an interface: check its spelling and its "use" statement.'];
        yield 'a class that does not exist in a union' => ['missingClassInUnion', 'The type "Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Compiler\Comment" of the parameter "$subject" of the voter "%s::missingClassInUnion()" is not a class or an interface'];
        yield 'two subjects' => ['twoSubjects', 'Cannot tell which of the parameters "$post" and "$comment" of the voter "%s::twoSubjects()" is the subject'];
        yield 'a return type that is not a vote' => ['returnsString', 'The voter "%s::returnsString()" must return a boolean or null, "string" declared.'];
        yield 'a void return type' => ['returnsVoid', 'The voter "%s::returnsVoid()" must return a boolean or null, "void" declared.'];
        yield 'an intersection as return type' => ['returnsIntersection', 'The voter "%s::returnsIntersection()" must return a boolean or null, "Countable&Stringable" declared.'];
        yield 'an ACCESS_* constant' => ['returnsInt', 'The voter "%s::returnsInt()" must return a boolean or null, "int" declared.'];
        yield 'two tokens' => ['twoTokens', 'The parameters "$token" and "$impersonator" of the voter "%s::twoTokens()" both receive the "token": declare it once.'];
        yield 'two votes' => ['twoVotes', 'The parameters "$vote" and "$otherVote" of the voter "%s::twoVotes()" both receive the "vote": declare it once.'];
        yield 'a vote that cannot be null' => ['requiredVote', 'The parameter "$vote" of the voter "%s::requiredVote()" must allow null'];
        yield 'a token implementation' => ['tokenImplementation', 'The parameter "$token" of the voter "%s::tokenImplementation()" receives the token: type it as "TokenInterface" and check the class of the token in the method.'];
        yield 'a union of token implementations' => ['tokenImplementations', 'The parameter "$token" of the voter "%s::tokenImplementations()" receives the token: type it as "TokenInterface"'];
        yield 'a token or a subject' => ['tokenOrPost', 'The parameter "$subject" of the voter "%s::tokenOrPost()" receives the token: type it as "TokenInterface"'];
        yield 'a vote or a subject' => ['voteOrPost', 'The parameter "$subject" of the voter "%s::voteOrPost()" receives the vote: type it as "?Vote".'];
        yield 'a vote subclass' => ['voteSubclass', 'The parameter "$vote" of the voter "%s::voteSubclass()" receives the vote: type it as "?Vote".'];
        yield 'an attribute that is not a string' => ['intAttribute', 'The parameter "$attribute" of the voter "%s::intAttribute()" receives the security attribute'];
        yield 'a variadic parameter' => ['variadic', 'The parameter "$posts" of the voter "%s::variadic()" cannot be variadic.'];
        yield 'a missing method' => ['missing', 'Invalid voter "rules": method "%s::missing()" does not exist or is not public.'];
        yield 'a private method' => ['hidden', 'Invalid voter "rules": method "%s::hidden()" does not exist or is not public.'];
    }

    #[DataProvider('provideInvalidSignatures')]
    public function testThrowsOnASignatureItCannotUse(string $method, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf($message, RegisterCallableVotersPassTest_Rules::class));

        $this->processMethod($method);
    }

    private function processMethod(string $method): Definition
    {
        $container = new ContainerBuilder();
        $container->register('rules', RegisterCallableVotersPassTest_Rules::class)
            ->addTag('.security.callable_voter', ['attributes' => ['POST_EDIT'], 'method' => $method, 'priority' => 0]);

        (new RegisterCallableVotersPass())->process($container);

        return $container->getDefinition('.security.voter.rules.'.$method);
    }
}

class RegisterCallableVotersPassTest_Post
{
    public function __construct(
        public bool $published = false,
    ) {
    }
}

class RegisterCallableVotersPassTest_Comment
{
}

class RegisterCallableVotersPassTest_Vote extends Vote
{
}

class RegisterCallableVotersPassTest_Rules
{
    public static int $instances = 0;

    public function __construct()
    {
        ++self::$instances;
    }

    public function published(?Vote $vote, RegisterCallableVotersPassTest_Post $post, string $attribute): ?false
    {
        if (!$post->published) {
            return null;
        }

        $vote?->addReason($attribute.' is denied on a published post.');

        return false;
    }

    public static function staticRule(RegisterCallableVotersPassTest_Post $post): ?true
    {
        return true;
    }

    public function returnsString(): string
    {
        return 'yes';
    }

    public function tokenImplementations(UsernamePasswordToken|NullToken $token): bool
    {
        return true;
    }

    public function tokenOrPost(TokenInterface|RegisterCallableVotersPassTest_Post $subject): bool
    {
        return true;
    }

    public function voteOrPost(Vote|RegisterCallableVotersPassTest_Post|null $subject): bool
    {
        return true;
    }

    public static function lateStaticRule(): bool
    {
        return self::class !== static::class;
    }

    public function mixedAttribute(mixed $attribute): bool
    {
        return true;
    }

    public function interface(\Countable $subject): bool
    {
        return true;
    }

    public function builtins(string|bool|array $subject): bool
    {
        return true;
    }

    public function returnsUntyped()
    {
        return true;
    }

    public function returnsMixed(): mixed
    {
        return true;
    }

    public function returnsNull(): null
    {
        return null;
    }

    public function returnsIntersection(): \Countable&\Stringable
    {
        throw new \LogicException('Should not be called.');
    }

    public function returnsInt(): int
    {
        return VoterInterface::ACCESS_GRANTED;
    }

    public function returnsVoid(): void
    {
    }

    public function none(): bool
    {
        return true;
    }

    public function tokenOnly(TokenInterface $token): bool
    {
        return true;
    }

    public function tokenThenPost(TokenInterface $token, RegisterCallableVotersPassTest_Post $post): bool
    {
        return true;
    }

    public function voteThenPost(?Vote $vote, RegisterCallableVotersPassTest_Post $post): bool
    {
        return true;
    }

    public function everything(string $attribute, RegisterCallableVotersPassTest_Post $post, TokenInterface $token, ?Vote $vote = null): bool
    {
        return true;
    }

    public function untypedAttribute($attribute, $subject): bool
    {
        return true;
    }

    public function untyped($subject): bool
    {
        return true;
    }

    public function mixed(mixed $subject): bool
    {
        return true;
    }

    public function post(RegisterCallableVotersPassTest_Post $post): bool
    {
        return true;
    }

    public function nullablePost(?RegisterCallableVotersPassTest_Post $post): bool
    {
        return true;
    }

    public function union(RegisterCallableVotersPassTest_Post|RegisterCallableVotersPassTest_Comment|null $subject): bool
    {
        return true;
    }

    public function builtin(int $subject): bool
    {
        return true;
    }

    public function float(?float $subject): bool
    {
        return true;
    }

    public function number(int|float $subject): bool
    {
        return true;
    }

    public function null(null $subject): bool
    {
        return true;
    }

    public function missingClass(Post $post): bool
    {
        return true;
    }

    public function missingClassInUnion(RegisterCallableVotersPassTest_Post|Comment $subject): bool
    {
        return true;
    }

    public function object(object $subject): bool
    {
        return true;
    }

    public function intersection(\Countable&\Stringable $subject): bool
    {
        return true;
    }

    public function iterable(iterable $subject): bool
    {
        return true;
    }

    public function twoSubjects(RegisterCallableVotersPassTest_Post $post, RegisterCallableVotersPassTest_Comment $comment): bool
    {
        return true;
    }

    public function twoTokens(TokenInterface $token, TokenInterface $impersonator): bool
    {
        return true;
    }

    public function twoVotes(?Vote $vote, ?Vote $otherVote): bool
    {
        return true;
    }

    public function requiredVote(Vote $vote): bool
    {
        return true;
    }

    public function tokenImplementation(UsernamePasswordToken $token): bool
    {
        return true;
    }

    public function voteSubclass(?RegisterCallableVotersPassTest_Vote $vote): bool
    {
        return true;
    }

    public function intAttribute(int $attribute): bool
    {
        return true;
    }

    public function variadic(RegisterCallableVotersPassTest_Post ...$posts): bool
    {
        return true;
    }

    private function hidden(): bool
    {
        return true;
    }
}

class RegisterCallableVotersPassTest_ExplainedRules
{
    public function __construct(
        private RegisterCallableVotersPassTest_Rules $inner,
    ) {
    }

    public function published(?Vote $vote, RegisterCallableVotersPassTest_Post $post, string $attribute): ?false
    {
        $vote?->addReason('Voted by the decorator.');

        return $this->inner->published($vote, $post, $attribute);
    }
}

class RegisterCallableVotersPassTest_UnrelatedDecorator
{
}

class RegisterCallableVotersPassTest_ExtendedRules extends RegisterCallableVotersPassTest_Rules
{
    public function archived(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return null;
    }
}

class RegisterCallableVotersPassTest_DecoratedRules
{
    public function same(RegisterCallableVotersPassTest_Post $post, TokenInterface $token): ?false
    {
        return null;
    }

    public function subject(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return null;
    }

    public function parameter(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return null;
    }

    public function order(RegisterCallableVotersPassTest_Post $post, TokenInterface $token): ?false
    {
        return null;
    }

    public function union(RegisterCallableVotersPassTest_Post|RegisterCallableVotersPassTest_Comment $subject): ?false
    {
        return null;
    }

    public static function staticRule(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return null;
    }
}

class RegisterCallableVotersPassTest_RedeclaringRules
{
    public function same(RegisterCallableVotersPassTest_Post $post, TokenInterface $token): ?false
    {
        return null;
    }

    public function subject(RegisterCallableVotersPassTest_Post|RegisterCallableVotersPassTest_Comment $post): ?false
    {
        return null;
    }

    public function parameter(RegisterCallableVotersPassTest_Post $post, ?Vote $vote = null): ?false
    {
        return null;
    }

    public function order(TokenInterface $token, RegisterCallableVotersPassTest_Post $post): ?false
    {
        return null;
    }

    public function union(RegisterCallableVotersPassTest_Comment|RegisterCallableVotersPassTest_Post $subject): ?false
    {
        return null;
    }

    public static function staticRule(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return false;
    }
}

class RegisterCallableVotersPassTest_InheritingRules extends RegisterCallableVotersPassTest_DecoratedRules
{
}

#[AsVoter('POST_EDIT')]
interface RegisterCallableVotersPassTest_InvokableRuleInterface
{
    public function __invoke(RegisterCallableVotersPassTest_Post $post): ?false;
}

class RegisterCallableVotersPassTest_InvokableRuleImplementation implements RegisterCallableVotersPassTest_InvokableRuleInterface
{
    public function __invoke(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return false;
    }
}

#[AsVoter('POST_EDIT')]
abstract class RegisterCallableVotersPassTest_AbstractInvokableRule
{
    public function __invoke(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return false;
    }
}

class RegisterCallableVotersPassTest_ChildOfAbstractInvokableRule extends RegisterCallableVotersPassTest_AbstractInvokableRule
{
}

#[AsVoter('POST_EDIT')]
class RegisterCallableVotersPassTest_RedeclaredInvokableRule extends RegisterCallableVotersPassTest_AbstractInvokableRule
{
}

class RegisterCallableVotersPassTest_RedeclaredInvokeMethod extends RegisterCallableVotersPassTest_AbstractInvokableRule
{
    #[AsVoter('POST_EDIT')]
    public function __invoke(RegisterCallableVotersPassTest_Post $post): ?false
    {
        return false;
    }
}

class RegisterCallableVotersPassTest_InvokableRule
{
    public function __invoke(RegisterCallableVotersPassTest_Post $post, TokenInterface $token): bool
    {
        return true;
    }
}

class RegisterCallableVotersPassTest_ProtectedRule
{
    #[AsVoter('POST_EDIT')]
    protected function isArchived(): ?false
    {
        return false;
    }
}

class RegisterCallableVotersPassTest_PrivateRule
{
    #[AsVoter('POST_EDIT')]
    private function isHidden(): ?false
    {
        return false;
    }
}

class RegisterCallableVotersPassTest_ChildOfPrivateRule extends RegisterCallableVotersPassTest_PrivateRule
{
}

class RegisterCallableVotersPassTest_MarkedRules
{
    #[AsVoter('POST_EDIT')]
    public function isArchived(): ?false
    {
        return null;
    }
}

class RegisterCallableVotersPassTest_OverridingRules extends RegisterCallableVotersPassTest_MarkedRules
{
    public function isArchived(): ?false
    {
        return null;
    }
}

#[AsVoter('POST_EDIT')]
class RegisterCallableVotersPassTest_MarkedInvokableRule
{
    public function __invoke(): ?false
    {
        return null;
    }
}

class RegisterCallableVotersPassTest_ChildOfInvokableRule extends RegisterCallableVotersPassTest_MarkedInvokableRule
{
}

class RegisterCallableVotersPassTest_RedeclaredAbstractRule extends RegisterCallableVotersPassTest_AbstractRule
{
    #[AsVoter('POST_EDIT')]
    public function isArchived(): ?false
    {
        return null;
    }
}

interface RegisterCallableVotersPassTest_LockRule
{
    #[AsVoter('POST_EDIT')]
    public function isLocked(): ?false;
}

class RegisterCallableVotersPassTest_LockedRule implements RegisterCallableVotersPassTest_LockRule
{
    public function isLocked(): ?false
    {
        return false;
    }
}

class RegisterCallableVotersPassTest_RedeclaredRule implements RegisterCallableVotersPassTest_LockRule
{
    #[AsVoter('POST_EDIT')]
    public function isLocked(): ?false
    {
        return false;
    }
}

abstract class RegisterCallableVotersPassTest_AbstractRule
{
    #[AsVoter('POST_EDIT')]
    abstract public function isArchived(): ?false;
}

class RegisterCallableVotersPassTest_ArchivedRule extends RegisterCallableVotersPassTest_AbstractRule
{
    public function isArchived(): ?false
    {
        return false;
    }
}

trait RegisterCallableVotersPassTest_TraitRules
{
    public function traitSelfType(self $subject): ?true
    {
        return true;
    }

    public function traitParentType(parent $subject): ?true
    {
        return true;
    }
}

class RegisterCallableVotersPassTest_CommentRules extends RegisterCallableVotersPassTest_Comment
{
    use RegisterCallableVotersPassTest_TraitRules;

    public function selfType(?self $subject): ?true
    {
        return true;
    }

    public function parentType(parent $subject): ?true
    {
        return true;
    }
}
