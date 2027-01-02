<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\DependencyInjection;

use Doctrine\ORM\Mapping\Entity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\KeyManagement\BlindIndex;
use Symfony\Component\KeyManagement\BlindIndex\AbstractBlindIndex;
use Symfony\Component\KeyManagement\BlindIndex\Projection\Email;
use Symfony\Component\KeyManagement\BlindIndex\Projection\Verbatim;
use Symfony\Component\KeyManagement\BlindIndexInterface;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\DependencyInjection\RegisterBlindIndexesPass;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\EventListener\BlindIndexListener;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Repository\BlindIndexResolver;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedEntity;
use Symfony\Component\KeyManagement\Ciphertext;
use Symfony\Component\KeyManagement\DataKeyHandle;
use Symfony\Component\KeyManagement\StoredKeyBlindIndex;

class RegisterBlindIndexesPassTest extends TestCase
{
    public function testTheIndexesAreKeyedByTheNameTheyCarry()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'email']);
        $container->register('app.domain_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'email-domain']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame(['email', 'email-domain'], array_keys($this->indexesOf($container)));
    }

    /**
     * Two columns holding an address are what keying by projection made impossible.
     */
    public function testTwoIndexesMayDeriveThroughOneProjection()
    {
        $container = $this->createContainer();
        $container->register('app.user_email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'user-email']);
        $container->register('app.contact_email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'contact-email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame(['user-email', 'contact-email'], array_keys($this->indexesOf($container)));
    }

    public function testTheNameIsResolvedFromTheParameterBag()
    {
        $container = $this->createContainer();
        $container->setParameter('app.index_name', 'email');
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => '%app.index_name%']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame(['email'], array_keys($this->indexesOf($container)));
    }

    public function testATagWithoutANameIsRefused()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "key_management.blind_index" tag of service "app.email_index" must carry an "index"');

        (new RegisterBlindIndexesPass())->process($container);
    }

    /**
     * This is the shape `ResolveInstanceofConditionalsPass` leaves behind.
     *
     * It adds the autoconfigured tag beside an explicit one rather than in its place, so a service
     * tagged by hand and autoconfigured carries the bare entry too.
     */
    public function testTheBareTagOfAutoconfigurationSitsBesideAnExplicitOne()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)
            ->addTag('key_management.blind_index', ['index' => 'email'])
            ->addTag('key_management.blind_index');

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame(['email'], array_keys($this->indexesOf($container)));
    }

    public function testAnIndexTaggedUnderTwoNamesIsRefused()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)
            ->addTag('key_management.blind_index', ['index' => 'email'])
            ->addTag('key_management.blind_index', ['index' => 'email-domain']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Service "app.email_index" is tagged "key_management.blind_index" under the names');

        (new RegisterBlindIndexesPass())->process($container);
    }

    public function testTwoIndexesUnderTheSameNameAreRefused()
    {
        $container = $this->createContainer();
        $container->register('app.first_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'email']);
        $container->register('app.second_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'email']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Services "app.first_index" and "app.second_index" are both blind indexes named "email"');

        (new RegisterBlindIndexesPass())->process($container);
    }

    public function testTheIndexDerivesItsTagsUnderTheNameOfItsTag()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame('email', $container->getDefinition('app.email_index')->getArgument('$name'));
    }

    /**
     * ResolveInstanceofConditionalsPass wraps every autoconfigured service in a child definition.
     */
    public function testTheNameOfAnAutoconfiguredIndexIsBound()
    {
        $container = $this->createContainer();
        $definition = (new ChildDefinition('app.email_index_instanceof'))->setClass(BlindIndex::class);
        $container->setDefinition('app.email_index', $definition);
        $definition->addTag('key_management.blind_index', ['index' => 'email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame('email', $definition->getArgument('$name'));
    }

    public function testAnAutowiredAndAutoconfiguredIndexCompiles()
    {
        $container = $this->createContainer();
        $container->registerForAutoconfiguration(BlindIndexInterface::class)->addTag('key_management.blind_index');
        $container->register('key_management.app', \stdClass::class);
        $container->register('app.index.user_email', BlindIndex::class)
            ->setAutowired(true)
            ->setAutoconfigured(true)
            ->setPublic(true)
            ->setArguments([
                '$kms' => new Reference('key_management.app'),
                '$wrappedKey' => new Definition(Ciphertext::class, ['wrapped', 'app-key']),
                '$projection' => new Definition(Email::class),
            ])
            ->addTag('key_management.blind_index', ['index' => 'user-email']);
        $container->addCompilerPass(new RegisterBlindIndexesPass());

        $container->compile();

        $this->assertSame('user-email', $container->getDefinition('app.index.user_email')->getArgument(2));
    }

    #[DataProvider('provideNameArguments')]
    public function testANameStatedAgainInTheArgumentsIsAccepted(array $arguments)
    {
        $container = $this->createContainer();
        $container->setParameter('app.index_name', 'email');
        $container->register('app.email_index', StoredKeyBlindIndex::class)
            ->setArguments($arguments)
            ->addTag('key_management.blind_index', ['index' => 'email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame($arguments, $container->getDefinition('app.email_index')->getArguments());
    }

    public static function provideNameArguments(): iterable
    {
        yield 'positional' => [[new Reference('store'), 'reference', 'email', new Reference('projection')]];
        yield 'named' => [['$store' => new Reference('store'), '$reference' => 'reference', '$name' => 'email', '$projection' => new Reference('projection')]];
        yield 'from a parameter' => [[new Reference('store'), 'reference', '%app.index_name%', new Reference('projection')]];
        yield 'from an env var' => [[new Reference('store'), 'reference', '%env(INDEX_NAME)%', new Reference('projection')]];
    }

    /**
     * Two indexes over one key tag a value alike when they derive under one name, whatever their tags say.
     */
    #[DataProvider('provideOtherNameArguments')]
    public function testAnIndexDerivingUnderAnotherNameIsRefused(array $arguments)
    {
        $container = $this->createContainer();
        $container->register('app.contact_email_index', StoredKeyBlindIndex::class)
            ->setArguments($arguments)
            ->addTag('key_management.blind_index', ['index' => 'contact-email']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Service "app.contact_email_index" is tagged "key_management.blind_index" for the index "contact-email" but derives its tags under "user-email"');

        (new RegisterBlindIndexesPass())->process($container);
    }

    public static function provideOtherNameArguments(): iterable
    {
        yield 'positional' => [[new Reference('store'), 'reference', 'user-email', new Reference('projection')]];
        yield 'named' => [['$store' => new Reference('store'), '$reference' => 'reference', '$name' => 'user-email', '$projection' => new Reference('projection')]];
    }

    public function testAnIndexOfItsOwnIsLeftAlone()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', \stdClass::class)->addTag('key_management.blind_index', ['index' => 'email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame([], $container->getDefinition('app.email_index')->getArguments());
    }

    /**
     * An index of the application's own, whatever it extends: a "$name" argument it has no reason
     * to declare is not this pass's to read.
     */
    public function testAnIndexExtendingTheAbstractOneIsLeftAlone()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', FixedNameIndex::class)->addTag('key_management.blind_index', ['index' => 'email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame([], $container->getDefinition('app.email_index')->getArguments());
    }

    public function testAClassIsTaggedWithTheSourceOfEachBlindIndex()
    {
        $definition = new ChildDefinition('');

        RegisterBlindIndexesPass::autoconfigure($definition, new Entity(), new \ReflectionClass(BlindIndexedEntity::class));

        $this->assertSame([
            ['property' => 'email', 'column' => 'emailIndex', 'index' => 'email'],
            ['property' => 'email', 'column' => 'emailDomainIndex', 'index' => 'email-domain'],
        ], $definition->getTag('key_management.blind_indexed_property'));
    }

    public function testTheResolverMapIsBuiltFromTheIndexedProperties()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'user-email']);
        $container->register('App\Entity\User', 'App\Entity\User')->addResourceTag('key_management.blind_indexed_property', [
            'property' => 'email',
            'column' => 'emailIndex',
            'index' => 'user-email',
        ]);

        (new RegisterBlindIndexesPass())->process($container);

        $resolver = $container->getDefinition('key_management.blind_index_resolver');
        $this->assertSame(BlindIndexResolver::class, $resolver->getClass());
        $this->assertSame(['App\Entity\User' => ['email' => ['emailIndex' => 'user-email']]], $resolver->getArgument(0));
        $this->assertTrue($container->hasAlias(BlindIndexResolver::class));
    }

    /**
     * The map is an argument: resolving its parameters here would resolve them twice.
     */
    public function testTheMapKeepsParametersForTheContainerToResolve()
    {
        $container = $this->createContainer();
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'user-email']);
        $container->register('App\Entity\User', 'App\Entity\User')->addResourceTag('key_management.blind_indexed_property', [
            'property' => 'email',
            'column' => 'emailIndex',
            'index' => '%app.index_name%',
        ]);

        (new RegisterBlindIndexesPass())->process($container);

        $map = $container->getDefinition('key_management.blind_index_resolver')->getArgument(0);
        $this->assertSame('%app.index_name%', $map['App\Entity\User']['email']['emailIndex']);
    }

    public function testTheListenerIsRemovedWhenNoIndexIsRegistered()
    {
        $container = $this->createContainer();

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertFalse($container->hasDefinition('key_management.blind_index_listener'));
    }

    public function testNothingHappensWithoutTheListener()
    {
        $container = new ContainerBuilder();
        $container->register('app.email_index', BlindIndex::class)->addTag('key_management.blind_index', ['index' => 'email']);

        (new RegisterBlindIndexesPass())->process($container);

        $this->assertSame(['service_container', 'app.email_index'], array_keys($container->getDefinitions()));
    }

    /**
     * @return array<string, \Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument>
     */
    private function indexesOf(ContainerBuilder $container): array
    {
        $locator = $container->getDefinition('key_management.blind_index_listener')->getArgument(0);

        return $container->getDefinition((string) $locator)->getArgument(0);
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('key_management.blind_index_listener', BlindIndexListener::class)
            ->setArguments([new ServiceLocator([])]);

        return $container;
    }
}

/**
 * An index naming itself, whose constructor therefore takes no name.
 */
final class FixedNameIndex extends AbstractBlindIndex
{
    public function __construct()
    {
        parent::__construct('user-email', new Verbatim());
    }

    protected function open(): DataKeyHandle
    {
        throw new \LogicException('not reached');
    }
}
