<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceiver;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceiver;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Command\DebugCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Messenger\Command\SetupTransportsCommand;
use Symfony\Component\Messenger\Command\ShowMessagesCommand;
use Symfony\Component\Messenger\DataCollector\MessengerDataCollector;
use Symfony\Component\Messenger\DependencyInjection\MessengerPass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Tests\Fixtures\ChildDummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DnfTypeArgumentHandler;
use Symfony\Component\Messenger\Tests\Fixtures\DummyCommand;
use Symfony\Component\Messenger\Tests\Fixtures\DummyCommandHandler;
use Symfony\Component\Messenger\Tests\Fixtures\DummyHandlerWithCustomMethods;
use Symfony\Component\Messenger\Tests\Fixtures\DummyHandlerWithStampArgument;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageInterface;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageInterfaceWithAttribute1;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageInterfaceWithAttribute2;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageWithAttribute;
use Symfony\Component\Messenger\Tests\Fixtures\DummyQuery;
use Symfony\Component\Messenger\Tests\Fixtures\DummyQueryHandler;
use Symfony\Component\Messenger\Tests\Fixtures\IntersectionTypeArgumentHandler;
use Symfony\Component\Messenger\Tests\Fixtures\MultipleBusesMessage;
use Symfony\Component\Messenger\Tests\Fixtures\MultipleBusesMessageHandler;
use Symfony\Component\Messenger\Tests\Fixtures\SecondMessage;
use Symfony\Component\Messenger\Tests\Fixtures\TaggedDummyHandler;
use Symfony\Component\Messenger\Tests\Fixtures\TaggedDummyHandlerWithUnionTypes;
use Symfony\Component\Messenger\Tests\Fixtures\ThirdMessage;
use Symfony\Component\Messenger\Tests\Fixtures\UnionBuiltinTypeArgumentHandler;
use Symfony\Component\Messenger\Tests\Fixtures\UnionTypeArgumentHandler;
use Symfony\Component\Messenger\Tests\Fixtures\UnionTypeOneMessage;
use Symfony\Component\Messenger\Tests\Fixtures\UnionTypeTwoMessage;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Messenger\TransportPauser;

class MessengerPassTest extends TestCase
{
    public function testProcess()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(DummyHandler::class, DummyHandler::class)
            ->addTag('messenger.message_handler')
        ;
        $container
            ->register(MissingArgumentTypeHandler::class, MissingArgumentTypeHandler::class)
            ->addTag('messenger.message_handler', ['handles' => SecondMessage::class])
        ;
        $container
            ->register(DummyReceiver::class, DummyReceiver::class)
            ->addTag('messenger.receiver')
        ;

        (new MessengerPass())->process($container);

        $this->assertFalse($container->hasDefinition('messenger.middleware.debug.logging'));

        $handlersLocatorDefinition = $container->getDefinition($busId.'.messenger.handlers_locator');
        $this->assertSame(HandlersLocator::class, $handlersLocatorDefinition->getClass());

        $handlerDescriptionMapping = $handlersLocatorDefinition->getArgument(0);
        $this->assertCount(2, $handlerDescriptionMapping);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [DummyHandler::class]);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, SecondMessage::class, [MissingArgumentTypeHandler::class]);

        $this->assertEquals(
            [DummyReceiver::class => new Reference(DummyReceiver::class)],
            $container->getDefinition('messenger.receiver_locator')->getArgument(0)
        );
    }

    public function testFromTransportViaTagAttribute()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(DummyHandler::class, DummyHandler::class)
            ->addTag('messenger.message_handler', ['from_transport' => 'async', 'method' => '__invoke'])
        ;

        (new MessengerPass())->process($container);

        $handlersLocatorDefinition = $container->getDefinition($busId.'.messenger.handlers_locator');
        $this->assertSame(HandlersLocator::class, $handlersLocatorDefinition->getClass());

        $handlerDescriptionMapping = $handlersLocatorDefinition->getArgument(0);
        $this->assertCount(1, $handlerDescriptionMapping);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [[DummyHandler::class, '__invoke']], [['from_transport' => 'async']]);
    }

    public function testTransportViaTagAttributeRoutesTheMessageAndBindsTheHandler()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container
            ->register(DummyHandler::class, DummyHandler::class)
            ->addTag('messenger.message_handler', ['transport' => 'async', 'method' => '__invoke'])
        ;

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);
        $this->assertCount(1, $handlerDescriptionMapping);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [[DummyHandler::class, '__invoke']], [['from_transport' => 'async']]);
        $this->assertSame([DummyMessage::class => ['async']], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsMergedWithTheConfiguredRouting()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([
            DummyMessage::class => ['sync'],
            SecondMessage::class => ['audit'],
        ]);
        $container->register('messenger.transport.sync', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'sync']);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register('app.first_handler', DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async']);
        $container->register('app.second_handler', DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'sync', 'from_transport' => 'sync']);
        $container->register('app.third_handler', DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async']);

        (new MessengerPass())->process($container);

        $this->assertSame([
            DummyMessage::class => ['sync', 'async'],
            SecondMessage::class => ['audit'],
        ], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsNotAddedWhenTheTransportIsRoutedByServiceId()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('messenger.senders_locator')->addArgument([DummyMessage::class => ['messenger.transport.async']]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async', 'method' => '__invoke']);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [[DummyHandler::class, '__invoke']], [['from_transport' => 'async']]);
        $this->assertSame([DummyMessage::class => ['messenger.transport.async']], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsAddedToTheAttributeRouting()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.audit', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'audit']);
        $container->register(MissingArgumentTypeHandler::class, MissingArgumentTypeHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessageWithAttribute::class, 'transport' => 'audit']);

        (new MessengerPass())->process($container);

        $this->assertSame([DummyMessageWithAttribute::class => ['first_sender', 'second_sender', 'audit']], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsAddedToTheNamespaceRouting()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument(['Symfony\Component\Messenger\Tests\Fixtures\*' => ['wild']]);
        $container->register('messenger.transport.audit', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'audit']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'audit']);

        (new MessengerPass())->process($container);

        $this->assertSame([
            'Symfony\Component\Messenger\Tests\Fixtures\*' => ['wild'],
            DummyMessage::class => ['wild', 'audit'],
        ], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsAddedToTheInterfaceRouting()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([DummyMessageInterface::class => ['async']]);
        $container->register('messenger.transport.audit', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'audit']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'audit']);

        (new MessengerPass())->process($container);

        $this->assertSame([
            DummyMessageInterface::class => ['async'],
            DummyMessage::class => ['async', 'audit'],
        ], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsAddedToTheFallbackRouting()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument(['*' => ['fallback']]);
        $container->register('messenger.transport.audit', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'audit']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'audit']);

        (new MessengerPass())->process($container);

        $this->assertSame([
            '*' => ['fallback'],
            DummyMessage::class => ['fallback', 'audit'],
        ], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsNotAddedWhenAWildcardRoutesToTheTransportServiceId()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument(['Symfony\Component\Messenger\Tests\Fixtures\*' => ['messenger.transport.audit']]);
        $container->register('messenger.transport.audit', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'audit']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'audit']);

        (new MessengerPass())->process($container);

        $this->assertSame([
            'Symfony\Component\Messenger\Tests\Fixtures\*' => ['messenger.transport.audit'],
            DummyMessage::class => ['messenger.transport.audit'],
        ], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsNotCheckedWithoutReceiverLocator()
    {
        $container = $this->getContainerBuilder();
        $container->removeDefinition('messenger.receiver_locator');
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async']);

        (new MessengerPass())->process($container);

        $this->assertSame([DummyMessage::class => ['async']], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    public function testTransportViaTagAttributeIsAddedToTheDebugCommandRouting()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([DummyMessage::class => ['sync']]);
        $container->register('messenger.transport.sync', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'sync']);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async']);
        $container->register('console.command.messenger_debug', DebugCommand::class)->addArgument([]);

        (new MessengerPass())->process($container);

        $this->assertSame([DummyMessage::class => ['sync']], $container->getDefinition('console.command.messenger_debug')->getArgument(1));
        $this->assertSame([DummyMessage::class => ['async']], $container->getDefinition('console.command.messenger_debug')->getArgument(5));
    }

    public function testTransportViaTagAttributeConflictingWithFromTransport()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async', 'from_transport' => 'sync']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\DummyHandler": the "transport" and "from_transport" options of the "messenger.message_handler" tag must have the same value, "async" and "sync" given.');

        (new MessengerPass())->process($container);
    }

    public function testTransportViaTagAttributeMustBeAConfiguredTransport()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register('messenger.transport.audit', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'audit']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'unknown']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\DummyHandler": the "transport" option refers to "unknown", which is not a configured transport (known ones are: "async", "audit").');

        (new MessengerPass())->process($container);
    }

    public function testTransportViaTagAttributeCannotRouteEveryMessage()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(MissingArgumentTypeHandler::class, MissingArgumentTypeHandler::class)->addTag('messenger.message_handler', ['handles' => '*', 'transport' => 'async']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\MissingArgumentTypeHandler": the "transport" option cannot be used with "*" as message type.');

        (new MessengerPass())->process($container);
    }

    public function testTransportViaTagAttributeNeedsTheSendersLocator()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\DummyHandler": the "transport" option needs the "messenger.senders_locator" service, which is not defined.');

        (new MessengerPass())->process($container);
    }

    public function testHandledMessageTypeResolvedWithMethodAndNoHandlesViaTagAttributes()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(DummyHandlerWithCustomMethods::class, DummyHandlerWithCustomMethods::class)
            ->addTag('messenger.message_handler', [
                'method' => 'handleDummyMessage',
            ])
            ->addTag('messenger.message_handler', [
                'method' => 'handleSecondMessage',
            ]);

        (new MessengerPass())->process($container);

        $handlersMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertArrayHasKey(DummyMessage::class, $handlersMapping);
        $this->assertHandlerDescriptor(
            $container,
            $handlersMapping,
            DummyMessage::class,
            [[DummyHandlerWithCustomMethods::class, 'handleDummyMessage']]
        );

        $this->assertArrayHasKey(SecondMessage::class, $handlersMapping);
        $this->assertHandlerDescriptor(
            $container,
            $handlersMapping,
            SecondMessage::class,
            [[DummyHandlerWithCustomMethods::class, 'handleSecondMessage']]
        );
    }

    public function testTaggedMessageHandler()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(TaggedDummyHandler::class, TaggedDummyHandler::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $handlersLocatorDefinition = $container->getDefinition($busId.'.messenger.handlers_locator');
        $this->assertSame(HandlersLocator::class, $handlersLocatorDefinition->getClass());

        $handlerDescriptionMapping = $handlersLocatorDefinition->getArgument(0);
        $this->assertCount(3, $handlerDescriptionMapping);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [TaggedDummyHandler::class], [[]]);
        $this->assertHandlerDescriptor(
            $container,
            $handlerDescriptionMapping,
            SecondMessage::class,
            [[TaggedDummyHandler::class, 'handleSecondMessage']]
        );
        $this->assertHandlerDescriptor(
            $container,
            $handlerDescriptionMapping,
            ThirdMessage::class,
            [
                [TaggedDummyHandler::class, 'handleThirdMessage'],
                [TaggedDummyHandler::class, 'handleThirdMessage'],
            ],
            [
                ['from_transport' => 'a'],
                ['from_transport' => 'b'],
            ],
        );
    }

    public function testTaggedMessageHandlerWithUnionTypes()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(TaggedDummyHandlerWithUnionTypes::class, TaggedDummyHandlerWithUnionTypes::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $handlersLocatorDefinition = $container->getDefinition($busId.'.messenger.handlers_locator');
        $this->assertSame(HandlersLocator::class, $handlersLocatorDefinition->getClass());

        $handlerDescriptionMapping = $handlersLocatorDefinition->getArgument(0);

        $this->assertCount(4, $handlerDescriptionMapping);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [TaggedDummyHandlerWithUnionTypes::class], [[]]);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, SecondMessage::class, [TaggedDummyHandlerWithUnionTypes::class], [[]]);
        $this->assertHandlerDescriptor(
            $container,
            $handlerDescriptionMapping,
            UnionTypeOneMessage::class,
            [[TaggedDummyHandlerWithUnionTypes::class, 'handleUnionTypeMessage']]
        );
        $this->assertHandlerDescriptor(
            $container,
            $handlerDescriptionMapping,
            UnionTypeTwoMessage::class,
            [[TaggedDummyHandlerWithUnionTypes::class, 'handleUnionTypeMessage']]
        );
    }

    public function testTaggedMessageHandlerWithStampArgument()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(DummyHandlerWithStampArgument::class, DummyHandlerWithStampArgument::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertCount(1, $handlerDescriptionMapping);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, [DummyHandlerWithStampArgument::class], [[]]);
    }

    public function testTaggedBatchMessageHandlerIsRegisteredOnce()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->registerForAutoconfiguration(BatchHandlerInterface::class)->addTag('messenger.message_handler');
        $container->registerAttributeForAutoconfiguration(AsMessageHandler::class, static function (ChildDefinition $definition, AsMessageHandler $attribute, \ReflectionClass|\ReflectionMethod $reflector): void {
            $tagAttributes = get_object_vars($attribute);
            $tagAttributes['from_transport'] = $tagAttributes['fromTransport'];
            unset($tagAttributes['fromTransport']);
            if ($reflector instanceof \ReflectionMethod) {
                $tagAttributes['method'] = $reflector->getName();
            }

            $definition->addTag('messenger.message_handler', $tagAttributes);
        });
        $container
            ->register(TaggedDummyBatchHandler::class, TaggedDummyBatchHandler::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertCount(1, $handlerDescriptionMapping);

        $handlerDescriptors = $handlerDescriptionMapping[DummyMessage::class]->getValues();
        $this->assertCount(1, $handlerDescriptors);

        $handlerDescriptorDefinition = $container->getDefinition((string) $handlerDescriptors[0]);
        $this->assertSame(['from_transport' => 'async'], $handlerDescriptorDefinition->getArgument(1));
        $this->assertEquals([new Reference(TaggedDummyBatchHandler::class), '__invoke'], $container->getDefinition((string) $handlerDescriptorDefinition->getArgument(0))->getArgument(0));
    }

    public function testHandlersOfTheSameClassAreAliasedByServiceId()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler');
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler');

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a', 'handler_b'], [['alias' => 'handler_a'], ['alias' => 'handler_b']]);
    }

    public function testHandlersOfTheSameClassHandlingDifferentMessagesAreAliased()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class]);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessageInterface::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a'], [['alias' => 'handler_a']]);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessageInterface::class, ['handler_b'], [['alias' => 'handler_b']]);
    }

    public function testHandlersOfTheSameClassHandlingAParentAndAChildClassAreAliased()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class]);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => ChildDummyMessage::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a'], [['alias' => 'handler_a']]);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, ChildDummyMessage::class, ['handler_b'], [['alias' => 'handler_b']]);
    }

    public function testHandlersOfTheSameClassHandlingUnrelatedInterfacesAreAliased()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessageInterfaceWithAttribute1::class]);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessageInterfaceWithAttribute2::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessageInterfaceWithAttribute1::class, ['handler_a'], [['alias' => 'handler_a']]);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessageInterfaceWithAttribute2::class, ['handler_b'], [['alias' => 'handler_b']]);
    }

    public function testHandlersOfTheSameClassHandlingUnrelatedClassesAreNotAliased()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class]);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => SecondMessage::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a']);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, SecondMessage::class, ['handler_b']);
    }

    public function testHandlerOfASharedClassIsAliasedOnEveryMessage()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class])
            ->addTag('messenger.message_handler', ['handles' => DummyMessageInterface::class]);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a', 'handler_b'], [['alias' => 'handler_a'], ['alias' => 'handler_b']]);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessageInterface::class, ['handler_a'], [['alias' => 'handler_a']]);
    }

    public function testHandlerOfAnUnsharedClassIsNotAliased()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class])
            ->addTag('messenger.message_handler', ['handles' => DummyMessageInterface::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a']);
        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessageInterface::class, ['handler_a']);
    }

    public function testHandlersOfTheSameClassOnDifferentBusesAreNotAliased()
    {
        $container = $this->getContainerBuilder($commandBusId = 'command_bus');
        $container->register($queryBusId = 'query_bus', MessageBusInterface::class)->setArgument(0, [])->addTag('messenger.bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler', ['bus' => $commandBusId]);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler', ['bus' => $queryBusId]);

        (new MessengerPass())->process($container);

        $this->assertHandlerDescriptor($container, $container->getDefinition($commandBusId.'.messenger.handlers_locator')->getArgument(0), DummyMessage::class, ['handler_a'], [['bus' => $commandBusId]]);
        $this->assertHandlerDescriptor($container, $container->getDefinition($queryBusId.'.messenger.handlers_locator')->getArgument(0), DummyMessage::class, ['handler_b'], [['bus' => $queryBusId]]);
    }

    public function testUserDefinedHandlerAliasIsKept()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container->register('handler_a', DummyHandler::class)->addTag('messenger.message_handler', ['alias' => 'first']);
        $container->register('handler_b', DummyHandler::class)->addTag('messenger.message_handler');

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['handler_a', 'handler_b'], [['alias' => 'first'], ['alias' => 'handler_b']]);
    }

    public function testHandlersWithoutConstraintsKeepTheirOrderAndIds()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => -5]);
        $container->register('b', DummyHandlerWithTwoMethods::class)
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'early'])
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'late', 'priority' => 5, 'from_transport' => 'async']);
        $container->register('c', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => null]);

        (new MessengerPass())->process($container);

        $this->assertSame(['b::late', 'b::early', 'c', 'a'], $this->getHandlerIds($container, DummyMessage::class));
        $this->assertTrue($container->hasDefinition('.messenger.method_on_object_wrapper.'.ContainerBuilder::hash(DummyMessage::class.':0:b:early:')));
        $this->assertTrue($container->hasDefinition('.messenger.method_on_object_wrapper.'.ContainerBuilder::hash(DummyMessage::class.':5:b:late:async')));
    }

    public function testAHandlerWithoutPriorityCanRunBeforeAnother()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['before' => 'a']);
        $container->register('c', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 5]);

        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'a', 'c'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testAHandlerWithoutPriorityCanRunAfterAnother()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['after' => ['c']]);
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->register('c', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => -5]);

        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'c', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testConstraintsReorderHandlersOfTheSamePriority()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10, 'before' => 'a']);

        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testAConstraintContradictingAnExplicitPriorityIsReported()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 0, 'before' => 'a']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Cannot order the handlers of "%s" on bus "message_bus": the priority of "b" (0) contradicts its "before" constraint on "a" (10): raise it to 10 or more, remove it, or drop the constraint.', DummyMessage::class));

        (new MessengerPass())->process($container);
    }

    public function testAConstraintCanTargetAClass()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandlerWithTwoMethods::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'early']);
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['before' => DummyHandlerWithTwoMethods::class]);

        (new MessengerPass())->process($container);

        $handlerDescriptionMapping = $container->getDefinition('message_bus.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor($container, $handlerDescriptionMapping, DummyMessage::class, ['b', ['a', 'early']]);
    }

    public function testAConstraintCanTargetAMethodOfAHandler()
    {
        $container = $this->getContainerBuilder();
        $container->register('multi', DummyHandlerWithTwoMethods::class)
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'early', 'priority' => 10])
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'late', 'priority' => -10]);
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['after' => 'multi::late']);

        (new MessengerPass())->process($container);

        $this->assertSame(['multi::early', 'multi::late', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testAMethodTargetOnAKnownHandlerMustExist()
    {
        $container = $this->getContainerBuilder();
        $container->register('multi', DummyHandlerWithTwoMethods::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'early']);
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['before' => 'multi::typo']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid "before" constraint on handler "a": "multi" does not handle "%s" on bus "message_bus" with method "typo".', DummyMessage::class));

        (new MessengerPass())->process($container);
    }

    public function testAConstraintCanTargetAnAliasOfAHandler()
    {
        $container = $this->getContainerBuilder();
        $container->register('debug.a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->setAlias('a', 'debug.a');
        $container->setAlias('app.a', 'a');
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['before' => 'a']);
        $container->register('c', DummyHandler::class)->addTag('messenger.message_handler', ['before' => 'app.a']);

        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'c', 'debug.a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testAMethodTargetCanUseAnAliasOfAHandler()
    {
        $container = $this->getContainerBuilder();
        $container->register('multi', DummyHandlerWithTwoMethods::class)
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'early', 'priority' => 10])
            ->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'late', 'priority' => -10]);
        $container->setAlias('app.multi', 'multi');
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['after' => 'app.multi::late']);

        (new MessengerPass())->process($container);

        $this->assertSame(['multi::early', 'multi::late', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testAMethodTargetOnAnAliasOfAKnownHandlerMustExist()
    {
        $container = $this->getContainerBuilder();
        $container->register('multi', DummyHandlerWithTwoMethods::class)->addTag('messenger.message_handler', ['handles' => DummyMessage::class, 'method' => 'early']);
        $container->setAlias('app.multi', 'multi');
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['before' => 'app.multi::typo']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid "before" constraint on handler "a": "app.multi" does not handle "%s" on bus "message_bus" with method "typo".', DummyMessage::class));

        (new MessengerPass())->process($container);
    }

    #[IgnoreDeprecations]
    public function testAConstraintTargetingADeprecatedAliasTriggersItsDeprecation()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->setAlias('old', 'a')->setDeprecated('vendor/pkg', '1.0', 'The "%alias_id%" alias is deprecated.');
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['before' => 'old::__invoke']);

        $this->expectUserDeprecationMessage('Since vendor/pkg 1.0: The "old" alias is deprecated. It is being referenced by the "before" constraint of the "b" service.');

        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testAConstraintOfADeprecatedHandlerTargetingADeprecatedAliasTriggersNoDeprecation()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler', ['priority' => 10]);
        $container->setAlias('old', 'a')->setDeprecated('vendor/pkg', '1.0', 'The "%alias_id%" alias is deprecated.');
        $container->register('b', DummyHandler::class)->setDeprecated('vendor/pkg', '1.0', 'The "%service_id%" service is deprecated.')->addTag('messenger.message_handler', ['before' => 'old']);

        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testConstraintsTargetingAnAbsentHandlerAreIgnored()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler');
        $container->register('b', DummyHandler::class)->addTag('messenger.message_handler', ['after' => 'not_installed', 'before' => 'absent::method']);

        (new MessengerPass())->process($container);

        $this->assertSame(['a', 'b'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testBeforeAndAfterAreReadFromTheAttribute()
    {
        $container = $this->getContainerBuilder();
        $container->register('a', DummyHandler::class)->addTag('messenger.message_handler');
        $container->register('b', OrderedDummyHandler::class)->setAutoconfigured(true);

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $this->assertSame(['b', 'a'], $this->getHandlerIds($container, DummyMessage::class));
    }

    public function testProcessHandlersByBus()
    {
        $container = $this->getContainerBuilder($commandBusId = 'command_bus');
        $container->register($queryBusId = 'query_bus', MessageBusInterface::class)->setArgument(0, [])->addTag('messenger.bus');
        $container->register('messenger.middleware.handle_message', HandleMessageMiddleware::class)
            ->addArgument(null)
            ->setAbstract(true)
        ;

        $middlewareHandlers = [['id' => 'handle_message']];

        $container->setParameter($commandBusId.'.middleware', $middlewareHandlers);
        $container->setParameter($queryBusId.'.middleware', $middlewareHandlers);

        $container->register(DummyCommandHandler::class)->addTag('messenger.message_handler', ['bus' => $commandBusId]);
        $container->register(DummyQueryHandler::class)->addTag('messenger.message_handler', ['bus' => $queryBusId]);
        $container->register(MultipleBusesMessageHandler::class)
            ->addTag('messenger.message_handler', ['bus' => $commandBusId])
            ->addTag('messenger.message_handler', ['bus' => $queryBusId])
        ;

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);

        $commandBusHandlersLocatorDefinition = $container->getDefinition($commandBusId.'.messenger.handlers_locator');
        $this->assertSame(HandlersLocator::class, $commandBusHandlersLocatorDefinition->getClass());

        $this->assertHandlerDescriptor(
            $container,
            $commandBusHandlersLocatorDefinition->getArgument(0),
            MultipleBusesMessage::class,
            [MultipleBusesMessageHandler::class],
            [['bus' => $commandBusId]]
        );
        $this->assertHandlerDescriptor(
            $container,
            $commandBusHandlersLocatorDefinition->getArgument(0),
            DummyCommand::class,
            [DummyCommandHandler::class],
            [['bus' => $commandBusId]]
        );

        $queryBusHandlersLocatorDefinition = $container->getDefinition($queryBusId.'.messenger.handlers_locator');
        $this->assertSame(HandlersLocator::class, $queryBusHandlersLocatorDefinition->getClass());
        $this->assertHandlerDescriptor(
            $container,
            $queryBusHandlersLocatorDefinition->getArgument(0),
            DummyQuery::class,
            [DummyQueryHandler::class],
            [['bus' => $queryBusId]]
        );
        $this->assertHandlerDescriptor(
            $container,
            $queryBusHandlersLocatorDefinition->getArgument(0),
            MultipleBusesMessage::class,
            [MultipleBusesMessageHandler::class],
            [['bus' => $queryBusId]]
        );
    }

    public function testProcessTagWithUnknownBus()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\Fixtures\DummyCommandHandler": bus "unknown_bus" specified on the tag "messenger.message_handler" does not exist (known ones are: "command_bus").');
        $container = $this->getContainerBuilder($commandBusId = 'command_bus');

        $container->register(DummyCommandHandler::class)->addTag('messenger.message_handler', ['bus' => 'unknown_bus']);

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);
    }

    public function testGetClassesFromTheAttribute()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(HandlerWithMultipleMessages::class, HandlerWithMultipleMessages::class)
            ->setAutoconfigured(true)
        ;
        $container
            ->register(PrioritizedHandler::class, PrioritizedHandler::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $handlersMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertArrayHasKey(DummyMessage::class, $handlersMapping);
        $this->assertHandlerDescriptor($container, $handlersMapping, DummyMessage::class, [HandlerWithMultipleMessages::class]);

        $this->assertArrayHasKey(SecondMessage::class, $handlersMapping);
        $this->assertHandlerDescriptor($container, $handlersMapping, SecondMessage::class, [PrioritizedHandler::class, HandlerWithMultipleMessages::class], [['priority' => 10]]);
    }

    public function testGetClassesAndMethodsAndPrioritiesFromTheAttribute()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(HandlerMappingMethods::class, HandlerMappingMethods::class)
            ->setAutoconfigured(true)
        ;
        $container
            ->register(PrioritizedHandler::class, PrioritizedHandler::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $handlersMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertArrayHasKey(DummyMessage::class, $handlersMapping);
        $this->assertArrayHasKey(SecondMessage::class, $handlersMapping);

        $dummyHandlerDescriptorReference = $handlersMapping[DummyMessage::class]->getValues()[0];
        $dummyHandlerDescriptorDefinition = $container->getDefinition($dummyHandlerDescriptorReference);

        $dummyHandlerReference = $dummyHandlerDescriptorDefinition->getArgument(0);
        $dummyHandlerDefinition = $container->getDefinition($dummyHandlerReference);

        $this->assertSame('Closure', $dummyHandlerDefinition->getClass());
        $this->assertEquals([new Reference(HandlerMappingMethods::class), 'dummyMethod'], $dummyHandlerDefinition->getArgument(0));
        $this->assertSame(['Closure', 'fromCallable'], $dummyHandlerDefinition->getFactory());

        $secondHandlerDescriptorReference = $handlersMapping[SecondMessage::class]->getValues()[1];
        $secondHandlerDescriptorDefinition = $container->getDefinition($secondHandlerDescriptorReference);

        $secondHandlerReference = $secondHandlerDescriptorDefinition->getArgument(0);
        $secondHandlerDefinition = $container->getDefinition($secondHandlerReference);
        $this->assertSame(PrioritizedHandler::class, $secondHandlerDefinition->getClass());
    }

    public function testRegisterAbstractHandler()
    {
        $container = $this->getContainerBuilder($messageBusId = 'message_bus');
        $container->register($messageBusId, MessageBusInterface::class)->addTag('messenger.bus')->setArgument(0, []);

        $container
            ->register(DummyHandler::class, DummyHandler::class)
            ->setAbstract(true);

        $container
            ->setDefinition($abstractDirectChildId = 'direct_child', new ChildDefinition(DummyHandler::class))
            ->setAbstract(true);

        $container
            ->setDefinition($abstractHandlerId = 'child', new ChildDefinition($abstractDirectChildId))
            ->addTag('messenger.message_handler');

        (new MessengerPass())->process($container);

        $messageHandlerMapping = $container->getDefinition($messageBusId.'.messenger.handlers_locator')->getArgument(0);
        $this->assertHandlerDescriptor(
            $container,
            $messageHandlerMapping,
            DummyMessage::class,
            [$abstractHandlerId]
        );
    }

    public function testThrowsExceptionIfTheHandlerClassDoesNotExist()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid service "NonExistentHandlerClass": class "NonExistentHandlerClass" does not exist.');
        $container = $this->getContainerBuilder();
        $container->register('message_bus', MessageBusInterface::class)->addTag('messenger.bus');
        $container
            ->register('NonExistentHandlerClass', 'NonExistentHandlerClass')
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testThrowsExceptionIfTheHandlerMethodDoesNotExist()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\HandlerMappingWithNonExistentMethod": method "Symfony\Component\Messenger\Tests\DependencyInjection\HandlerMappingWithNonExistentMethod::dummyMethod()" does not exist.');
        $container = $this->getContainerBuilder();
        $container->register('message_bus', MessageBusInterface::class)->addTag('messenger.bus');
        $container
            ->register(HandlerMappingWithNonExistentMethod::class, HandlerMappingWithNonExistentMethod::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);
    }

    public function testItRegistersReceivers()
    {
        $container = $this->getContainerBuilder();
        $container->register('message_bus', MessageBusInterface::class)->addTag('messenger.bus');
        $container->register(AmqpReceiver::class, AmqpReceiver::class)->addTag('messenger.receiver', ['alias' => 'amqp']);

        (new MessengerPass())->process($container);

        $this->assertEquals(['amqp' => new Reference(AmqpReceiver::class), AmqpReceiver::class => new Reference(AmqpReceiver::class)], $container->getDefinition('messenger.receiver_locator')->getArgument(0));
    }

    public function testItRegistersReceiversWithoutTagName()
    {
        $container = $this->getContainerBuilder();
        $container->register('message_bus', MessageBusInterface::class)->addTag('messenger.bus');
        $container->register(AmqpReceiver::class, AmqpReceiver::class)->addTag('messenger.receiver');

        (new MessengerPass())->process($container);

        $this->assertEquals([AmqpReceiver::class => new Reference(AmqpReceiver::class)], $container->getDefinition('messenger.receiver_locator')->getArgument(0));
    }

    public function testItRegistersMultipleReceiversAndSetsTheReceiverNamesOnTheCommand()
    {
        $container = $this->getContainerBuilder();
        $container->register('console.command.messenger_consume_messages', ConsumeMessagesCommand::class)->setArguments([
            null,
            new Reference('messenger.receiver_locator'),
            null,
            null,
            null,
            null,
            [],
        ]);

        $container->register(AmqpReceiver::class, AmqpReceiver::class)->addTag('messenger.receiver', ['alias' => 'amqp']);
        $container->register(DoctrineReceiver::class, DoctrineReceiver::class)->addTag('messenger.receiver', ['alias' => 'doctrine', 'priority' => 1]);
        $container->register(DummyReceiver::class, DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'dummy']);

        (new MessengerPass())->process($container);

        $this->assertSame(['doctrine', 'amqp', 'dummy'], $container->getDefinition('console.command.messenger_consume_messages')->getArgument(4));
    }

    public function testItSetsTheReceiverNamesOnTheSetupTransportsCommand()
    {
        $container = $this->getContainerBuilder();
        $container->register('console.command.messenger_setup_transports', SetupTransportsCommand::class)->setArguments([
            new Reference('messenger.receiver_locator'),
            null,
        ]);

        $container->register(AmqpReceiver::class, AmqpReceiver::class)->addTag('messenger.receiver', ['alias' => 'amqp']);
        $container->register(DoctrineReceiver::class, DoctrineReceiver::class)->addTag('messenger.receiver', ['alias' => 'doctrine', 'priority' => 1]);
        $container->register(DummyReceiver::class, DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'dummy']);

        (new MessengerPass())->process($container);

        $this->assertSame(['doctrine', 'amqp', 'dummy'], $container->getDefinition('console.command.messenger_setup_transports')->getArgument(1));
    }

    public function testItSetsTheReceiverNamesOnTheShowMessagesCommand()
    {
        $container = $this->getContainerBuilder();
        $container->register('console.command.messenger_show', ShowMessagesCommand::class)->setArguments([
            new Reference('messenger.receiver_locator'),
            null,
            null,
        ]);

        $container->register(AmqpReceiver::class, AmqpReceiver::class)->addTag('messenger.receiver', ['alias' => 'amqp']);
        $container->register(DummyReceiver::class, DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'dummy']);

        (new MessengerPass())->process($container);

        $this->assertSame(['amqp', 'dummy'], $container->getDefinition('console.command.messenger_show')->getArgument(1));
    }

    public function testOnlyTransportsThatWorkersCanConsumeCanBePaused()
    {
        $container = $this->getContainerBuilder();
        $ids = ['messenger.transport_pauser', 'console.command.messenger_pause_transports', 'console.command.messenger_resume_transports'];

        foreach ($ids as $id) {
            $container->register($id, \stdClass::class)->setArguments([null, null, null]);
        }

        $container->register(AmqpReceiver::class, AmqpReceiver::class)->addTag('messenger.receiver', ['alias' => 'amqp']);
        $container->register(DummyReceiver::class, DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'dummy']);
        $container->register('messenger.transport.sync', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'sync', 'is_sync' => true, 'is_consumable' => false]);
        // a worker can still consume it when it is given by name
        $container->register('messenger.transport.other_application', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'other_application', 'is_consumable' => false]);

        (new MessengerPass())->process($container);

        foreach ($ids as $id) {
            $this->assertSame(['amqp', 'dummy', 'other_application'], $container->getDefinition($id)->getArgument(1));
        }
    }

    public function testATransportIsPausedUnderAllTheNamesThatWorkersCanConsume()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.transport_pauser', TransportPauser::class)->setArguments([new Definition(ArrayAdapter::class), null, null])->setPublic(true);
        $container->register('messenger.transport.emails', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'mails'])
            ->addTag('messenger.receiver', ['alias' => 'emails']);
        $container->register('app.receiver', DummyReceiver::class)->addTag('messenger.receiver');

        (new MessengerPass())->process($container);

        $pauser = $container->get('messenger.transport_pauser');
        $pauser->pause('emails');

        $this->assertTrue($pauser->isPaused('emails'));
        $this->assertTrue($pauser->isPaused('mails'));
        $this->assertTrue($pauser->isPaused('messenger.transport.emails'));
        $this->assertFalse($pauser->isPaused('app.receiver'));

        $pauser->pause('app.receiver');

        $this->assertTrue($pauser->isPaused('app.receiver'));
    }

    public function testOnlyConsumableTransportsAreAddedToConsumeCommand()
    {
        $container = new ContainerBuilder();

        $container->register('messenger.transport.async', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register('messenger.transport.sync', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'sync', 'is_consumable' => false]);
        $container->register('messenger.transport.other_application', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'other_application', 'is_consumable' => false]);
        $container->register('messenger.receiver_locator', ServiceLocator::class)
            ->setArguments([[]]);

        $container->register('console.command.messenger_consume_messages', ConsumeMessagesCommand::class)
            ->setArguments([
                null,
                null,
                null,
                null,
                null,
                null,
                [],
            ]);

        (new MessengerPass())->process($container);

        $this->assertSame(
            ['async'],
            $container->getDefinition('console.command.messenger_consume_messages')->getArgument(4)
        );
    }

    public function testItRegistersHandlersOnDifferentBuses()
    {
        $container = $this->getContainerBuilder($eventsBusId = 'event_bus');
        $container->register($commandsBusId = 'command_bus', MessageBusInterface::class)->addTag('messenger.bus')->setArgument(0, []);

        $container
            ->register(HandlerOnSpecificBuses::class, HandlerOnSpecificBuses::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);

        $eventsHandlerMapping = $container->getDefinition($eventsBusId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor(
            $container,
            $eventsHandlerMapping,
            DummyMessage::class,
            [[HandlerOnSpecificBuses::class, 'dummyMethodForEvents']],
            [['bus' => 'event_bus']]
        );

        $commandsHandlerMapping = $container->getDefinition($commandsBusId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertHandlerDescriptor(
            $container,
            $commandsHandlerMapping,
            DummyMessage::class,
            [[HandlerOnSpecificBuses::class, 'dummyMethodForCommands']],
            [['bus' => 'command_bus']]
        );
    }

    public function testItThrowsAnExceptionOnUnknownBus()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\HandlerOnUndefinedBus": bus "some_undefined_bus" specified on the tag "messenger.message_handler" does not exist (known ones are: "message_bus").');
        $container = $this->getContainerBuilder();
        $container
            ->register(HandlerOnUndefinedBus::class, HandlerOnUndefinedBus::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);
    }

    public function testUndefinedMessageClassForHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\UndefinedMessageHandler": class or interface "Symfony\Component\Messenger\Tests\DependencyInjection\UndefinedMessage" used as argument type in method "Symfony\Component\Messenger\Tests\DependencyInjection\UndefinedMessageHandler::__invoke()" not found.');
        $container = $this->getContainerBuilder();
        $container
            ->register(UndefinedMessageHandler::class, UndefinedMessageHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testUndefinedMessageClassForHandlerViaAttribute()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\UndefinedMessageHandlerViaAttribute": class or interface "Symfony\Component\Messenger\Tests\DependencyInjection\UndefinedMessage" used as argument type in method "Symfony\Component\Messenger\Tests\DependencyInjection\UndefinedMessageHandlerViaAttribute::__invoke()" not found.');
        $container = $this->getContainerBuilder();
        $container
            ->register(UndefinedMessageHandlerViaAttribute::class, UndefinedMessageHandlerViaAttribute::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new MessengerPass())->process($container);
    }

    public function testNotInvokableHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\NotInvokableHandler": class "Symfony\Component\Messenger\Tests\DependencyInjection\NotInvokableHandler" must have an "__invoke()" method.');
        $container = $this->getContainerBuilder();
        $container
            ->register(NotInvokableHandler::class, NotInvokableHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testMissingArgumentHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\MissingArgumentHandler": method "Symfony\Component\Messenger\Tests\DependencyInjection\MissingArgumentHandler::__invoke()" requires at least one argument, first one being the message it handles.');
        $container = $this->getContainerBuilder();
        $container
            ->register(MissingArgumentHandler::class, MissingArgumentHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testMissingArgumentTypeHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\MissingArgumentTypeHandler": argument "$message" of method "Symfony\Component\Messenger\Tests\DependencyInjection\MissingArgumentTypeHandler::__invoke()" must have a type-hint corresponding to the message class it handles.');
        $container = $this->getContainerBuilder();
        $container
            ->register(MissingArgumentTypeHandler::class, MissingArgumentTypeHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testBuiltinArgumentTypeHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\BuiltinArgumentTypeHandler": type-hint of argument "$message" in method "Symfony\Component\Messenger\Tests\DependencyInjection\BuiltinArgumentTypeHandler::__invoke()" must be a class , "string" given.');
        $container = $this->getContainerBuilder();
        $container
            ->register(BuiltinArgumentTypeHandler::class, BuiltinArgumentTypeHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testUnionTypeArgumentsTypeHandler()
    {
        $container = $this->getContainerBuilder($busId = 'message_bus');
        $container
            ->register(UnionTypeArgumentHandler::class, UnionTypeArgumentHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);

        $handlersMapping = $container->getDefinition($busId.'.messenger.handlers_locator')->getArgument(0);

        $this->assertArrayHasKey(ChildDummyMessage::class, $handlersMapping);
        $this->assertArrayHasKey(DummyMessage::class, $handlersMapping);
        $this->assertHandlerDescriptor($container, $handlersMapping, ChildDummyMessage::class, [UnionTypeArgumentHandler::class]);
        $this->assertHandlerDescriptor($container, $handlersMapping, DummyMessage::class, [UnionTypeArgumentHandler::class]);
    }

    public function testUnionBuiltinArgumentTypeHandlerWithCustomMethod()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid handler service "%s": type-hint of argument "$message" in method "%s::handle()" must be a class , "string|int" given.', UnionBuiltinTypeArgumentMethodHandler::class, UnionBuiltinTypeArgumentMethodHandler::class));
        $container = $this->getContainerBuilder();
        $container
            ->register(UnionBuiltinTypeArgumentMethodHandler::class, UnionBuiltinTypeArgumentMethodHandler::class)
            ->addTag('messenger.message_handler', ['method' => 'handle'])
        ;

        (new MessengerPass())->process($container);
    }

    public function testUnionBuiltinArgumentTypeHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid handler service "%s": type-hint of argument "$message" in method "%s::__invoke()" must be a class , "string|int" given.', UnionBuiltinTypeArgumentHandler::class, UnionBuiltinTypeArgumentHandler::class));
        $container = $this->getContainerBuilder();
        $container
            ->register(UnionBuiltinTypeArgumentHandler::class, UnionBuiltinTypeArgumentHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testIntersectionTypeArgumentHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid handler service "%s": type-hint of argument "$message" in method "%s::__invoke()" cannot be or contain an intersection type, "%s" given. Use the "handles" tag attribute to define the handled message class instead.', IntersectionTypeArgumentHandler::class, IntersectionTypeArgumentHandler::class, DummyMessageInterface::class.'&Countable'));
        $container = $this->getContainerBuilder();
        $container
            ->register(IntersectionTypeArgumentHandler::class, IntersectionTypeArgumentHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testDnfTypeArgumentHandler()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid handler service "%s": type-hint of argument "$message" in method "%s::__invoke()" cannot be or contain an intersection type, "(%s)|%s" given. Use the "handles" tag attribute to define the handled message class instead.', DnfTypeArgumentHandler::class, DnfTypeArgumentHandler::class, DummyMessageInterface::class.'&Countable', ChildDummyMessage::class));
        $container = $this->getContainerBuilder();
        $container
            ->register(DnfTypeArgumentHandler::class, DnfTypeArgumentHandler::class)
            ->addTag('messenger.message_handler')
        ;

        (new MessengerPass())->process($container);
    }

    public function testNeedsToHandleAtLeastOneMessage()
    {
        $container = $this->getContainerBuilder();
        $container
            ->register(HandleNoMessageHandler::class, HandleNoMessageHandler::class)
            ->setAutoconfigured(true)
        ;

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid handler service "Symfony\Component\Messenger\Tests\DependencyInjection\HandleNoMessageHandler": method "Symfony\Component\Messenger\Tests\DependencyInjection\HandleNoMessageHandler::__invoke()" requires at least one argument, first one being the message it handles.');

        (new MessengerPass())->process($container);
    }

    public function testRegistersTraceableBusesToCollector()
    {
        $container = $this->getContainerBuilder($fooBusId = 'messenger.bus.foo');
        $container->register('data_collector.messenger', MessengerDataCollector::class);
        $container->setParameter('kernel.debug', true);

        (new MessengerPass())->process($container);

        $this->assertTrue($container->hasDefinition($debuggedFooBusId = 'debug.traced.'.$fooBusId));
        $this->assertSame([$fooBusId, null, 0], $container->getDefinition($debuggedFooBusId)->getDecoratedService());
        $this->assertEquals([['registerBus', [$fooBusId, new Reference($debuggedFooBusId)]]], $container->getDefinition('data_collector.messenger')->getMethodCalls());
    }

    public function testRegistersMiddlewareFromServices()
    {
        $container = $this->getContainerBuilder($fooBusId = 'messenger.bus.foo');
        $container->register('middleware_with_factory', UselessMiddleware::class)->addArgument('some_default')->setAbstract(true);
        $container->register('middleware_with_factory_using_default', UselessMiddleware::class)->addArgument('some_default')->setAbstract(true);
        $container->register(UselessMiddleware::class, UselessMiddleware::class);

        $container->setParameter($middlewareParameter = $fooBusId.'.middleware', [
            ['id' => UselessMiddleware::class],
            ['id' => 'middleware_with_factory', 'arguments' => ['index_0' => 'foo', 'bar']],
            ['id' => 'middleware_with_factory', 'arguments' => $factoryChildMiddlewareArgs2 = ['index_0' => 'baz']],
            ['id' => 'middleware_with_factory_using_default'],
        ]);

        (new MessengerPass())->process($container);
        (new ResolveChildDefinitionsPass())->process($container);

        $this->assertTrue($container->hasDefinition(
            $factoryChildMiddlewareArgs1Id = $fooBusId.'.middleware.middleware_with_factory'
        ));
        $this->assertEquals(
            ['foo', 'bar'],
            $container->getDefinition($factoryChildMiddlewareArgs1Id)->getArguments(),
            'parent default argument is overridden, and next ones appended'
        );

        $this->assertTrue($container->hasDefinition(
            $factoryChildMiddlewareArgs2Id = $fooBusId.'.middleware.middleware_with_factory.'.ContainerBuilder::hash($factoryChildMiddlewareArgs2)
        ));
        $this->assertEquals(
            ['baz'],
            $container->getDefinition($factoryChildMiddlewareArgs2Id)->getArguments(),
            'parent default argument is overridden, and next ones appended'
        );

        $this->assertTrue($container->hasDefinition(
            $factoryWithDefaultChildMiddlewareId = $fooBusId.'.middleware.middleware_with_factory_using_default'
        ));
        $this->assertEquals(
            ['some_default'],
            $container->getDefinition($factoryWithDefaultChildMiddlewareId)->getArguments(),
            'parent default argument is used'
        );

        $this->assertEquals([
            new Reference(UselessMiddleware::class),
            new Reference($factoryChildMiddlewareArgs1Id),
            new Reference($factoryChildMiddlewareArgs2Id),
            new Reference($factoryWithDefaultChildMiddlewareId),
        ], $container->getDefinition($fooBusId)->getArgument(0)->getValues());
        $this->assertFalse($container->hasParameter($middlewareParameter));
    }

    public function testCannotRegistersAnUndefinedMiddleware()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware: service "not_defined_middleware" not found.');
        $container = $this->getContainerBuilder($fooBusId = 'messenger.bus.foo');
        $container->setParameter($fooBusId.'.middleware', [
            ['id' => 'not_defined_middleware', 'arguments' => []],
        ]);

        (new MessengerPass())->process($container);
    }

    public function testMiddlewareFactoryDefinitionMustBeAbstract()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware factory "not_an_abstract_definition": a middleware factory must be an abstract definition.');
        $container = $this->getContainerBuilder($fooBusId = 'messenger.bus.foo');
        $container->register('not_an_abstract_definition', UselessMiddleware::class);
        $container->setParameter($fooBusId.'.middleware', [
            ['id' => 'not_an_abstract_definition', 'arguments' => ['foo']],
        ]);

        (new MessengerPass())->process($container);
    }

    public function testItRegistersTheDebugCommand()
    {
        $container = $this->getContainerBuilder($commandBusId = 'command_bus');
        $container->register($queryBusId = 'query_bus', MessageBusInterface::class)->setArgument(0, [])->addTag('messenger.bus');
        $container->register($emptyBus = 'empty_bus', MessageBusInterface::class)->setArgument(0, [])->addTag('messenger.bus');
        $container->register('messenger.middleware.handle_message', HandleMessageMiddleware::class)
            ->addArgument(null)
            ->setAbstract(true)
        ;

        $container->register('console.command.messenger_debug', DebugCommand::class)->addArgument([]);

        $middlewareHandlers = [['id' => 'handle_message']];

        $container->setParameter($commandBusId.'.middleware', $middlewareHandlers);
        $container->setParameter($queryBusId.'.middleware', $middlewareHandlers);

        $container->register(DummyCommandHandler::class)->addTag('messenger.message_handler', ['bus' => $commandBusId]);
        $container->register(DummyQueryHandler::class)->addTag('messenger.message_handler', ['bus' => $queryBusId]);
        $container->register(MultipleBusesMessageHandler::class)
            ->addTag('messenger.message_handler', ['bus' => $commandBusId])
            ->addTag('messenger.message_handler', ['bus' => $queryBusId])
        ;

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);

        $this->assertEquals([
            $commandBusId => [
                DummyCommand::class => [[DummyCommandHandler::class, ['bus' => $commandBusId]]],
                MultipleBusesMessage::class => [[MultipleBusesMessageHandler::class, ['bus' => $commandBusId]]],
            ],
            $queryBusId => [
                DummyQuery::class => [[DummyQueryHandler::class, ['bus' => $queryBusId]]],
                MultipleBusesMessage::class => [[MultipleBusesMessageHandler::class, ['bus' => $queryBusId]]],
            ],
            $emptyBus => [],
        ], $container->getDefinition('console.command.messenger_debug')->getArgument(0));
    }

    public function testItAddsMiddlewareToTheDebugCommand()
    {
        $container = $this->getContainerBuilder($fooBusId = 'messenger.bus.foo');
        $container->register($barBusId = 'messenger.bus.bar', MessageBusInterface::class)->setArgument(0, [])->addTag('messenger.bus');
        $container->register($bazBusId = 'messenger.bus.baz', MessageBusInterface::class)
            ->setArgument(0, new IteratorArgument([new Reference(UselessMiddleware::class)]))
            ->addTag('messenger.bus');
        $container->register('middleware_with_factory', UselessMiddleware::class)->setAbstract(true);
        $container->register(UselessMiddleware::class, UselessMiddleware::class);
        $container->register('console.command.messenger_debug', DebugCommand::class)->addArgument([]);

        $container->setParameter($fooBusId.'.middleware', [
            ['id' => 'middleware_with_factory'],
            ['id' => UselessMiddleware::class],
        ]);

        (new MessengerPass())->process($container);

        $this->assertSame([
            $fooBusId => [
                [$fooBusId.'.middleware.middleware_with_factory', UselessMiddleware::class],
                [UselessMiddleware::class, UselessMiddleware::class],
            ],
            $barBusId => [],
            $bazBusId => [
                [UselessMiddleware::class, UselessMiddleware::class],
            ],
        ], $container->getDefinition('console.command.messenger_debug')->getArgument('$middleware'));
    }

    public function testItAddsTaggedIteratorMiddlewareToTheDebugCommand()
    {
        $container = $this->getContainerBuilder($busId = 'messenger.bus.foo');
        $container->getDefinition($busId)->setArgument(0, new TaggedIteratorArgument('app.middleware'));
        $container->register('second_middleware', UselessMiddleware::class)->addTag('app.middleware', ['priority' => -1]);
        $container->register('first_middleware', UselessMiddleware::class)->addTag('app.middleware', ['priority' => 1]);
        $container->register('console.command.messenger_debug', DebugCommand::class)->addArgument([]);

        (new MessengerPass())->process($container);

        $this->assertSame([
            $busId => [
                ['first_middleware', UselessMiddleware::class],
                ['second_middleware', UselessMiddleware::class],
            ],
        ], $container->getDefinition('console.command.messenger_debug')->getArgument('$middleware'));
    }

    public function testItAddsMiddlewareToTheDebugCommandWithoutSendersLocator()
    {
        $container = new ContainerBuilder();
        $container->register('message_bus', MessageBusInterface::class)->addArgument([])->addTag('messenger.bus');
        $container->register(UselessMiddleware::class, UselessMiddleware::class);
        $container->setParameter('message_bus.middleware', [['id' => UselessMiddleware::class]]);
        $container->register('console.command.messenger_debug', DebugCommand::class)->addArgument([])->setPublic(true);
        $container->addCompilerPass(new MessengerPass());
        $container->compile();

        $tester = new CommandTester($container->get('console.command.messenger_debug'));
        $tester->execute(['--middleware' => true], ['decorated' => false]);

        $this->assertStringContainsString(UselessMiddleware::class, $tester->getDisplay(true));
    }

    public function testItStopsOnCircularMiddlewareParentsForTheDebugCommand()
    {
        $container = $this->getContainerBuilder($busId = 'messenger.bus.foo');
        $container->getDefinition($busId)->setArgument(0, [new Reference('middleware_a')]);
        $container->setDefinition('middleware_a', new ChildDefinition('middleware_b'));
        $container->setDefinition('middleware_b', new ChildDefinition('middleware_a'));
        $container->register('console.command.messenger_debug', DebugCommand::class)->addArgument([]);

        (new MessengerPass())->process($container);

        $this->assertSame([$busId => [['middleware_a', null]]], $container->getDefinition('console.command.messenger_debug')->getArgument('$middleware'));
    }

    public function testItAddsRoutingToTheDebugCommand()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.senders_locator')->addArgument([
            DummyCommand::class => ['first_sender'],
            'Symfony\Component\Messenger\Tests\Fixtures\*' => ['third_sender'],
        ]);

        $container->register('messenger.transport.first_sender', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'first_sender']);
        $container->register('messenger.transport.second_sender', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'second_sender']);
        $container->register('messenger.transport.third_sender', DummyReceiver::class)
            ->addTag('messenger.receiver', ['alias' => 'third_sender']);
        $container->register(DummyMessage::class, DummyMessage::class)
            ->addResourceTag('messenger.message', ['transport' => ['second_sender']]);
        $container->register('app.dummy_command_message', DummyCommand::class)
            ->addResourceTag('messenger.message', ['transport' => 'third_sender']);
        $container->register('messenger.failure.send_failed_message_to_failure_transport_listener')
            ->setArguments([null, null, [
                'first_sender' => 'third_sender',
                'second_sender' => 'third_sender',
            ]]);

        $container->register('console.command.messenger_debug', DebugCommand::class)
            ->addArgument([]);

        (new MessengerPass())->process($container);

        $commandDefinition = $container->getDefinition('console.command.messenger_debug');
        $this->assertSame([
            DummyCommand::class => ['first_sender'],
            'Symfony\Component\Messenger\Tests\Fixtures\*' => ['third_sender'],
        ], $commandDefinition->getArgument(1));
        $this->assertSame([
            'first_sender' => 'messenger.transport.first_sender',
            'second_sender' => 'messenger.transport.second_sender',
            'third_sender' => 'messenger.transport.third_sender',
        ], $commandDefinition->getArgument(2));
        $this->assertSame([
            DummyMessage::class => ['second_sender'],
            DummyCommand::class => ['third_sender'],
        ], $commandDefinition->getArgument(3));
        $this->assertSame([
            'first_sender' => 'third_sender',
            'second_sender' => 'third_sender',
        ], $commandDefinition->getArgument(4));
    }

    public function testKeepsTheSigningSerializersOfTransportsWhenAMessageTypeRequiresASignature()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.middleware.handle_message', HandleMessageMiddleware::class)
            ->setAbstract(true)
        ;

        $container
            ->register(DummyHandler::class)
            ->addTag('messenger.message_handler', ['sign' => true])
        ;

        $this->registerSigningSerializers($container);

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);

        $this->assertSame([DummyMessage::class], $container->getDefinition('.messenger.signing_serializer.message_types')->getArgument(2));
        $this->assertInstanceOf(ChildDefinition::class, $container->getDefinition('.messenger.transport.async.signing_serializer'));
        $this->assertInstanceOf(ChildDefinition::class, $signed = $container->getDefinition('.messenger.transport.signed.signing_serializer'));
        $this->assertSame('messenger.signing_serializer', $signed->getParent());
        $this->assertSame([null, 'signing-key', 'sha256', false], array_values($container->getDefinition('messenger.signing_serializer')->getArguments()));
    }

    public function testAllSignedMessagesAreMapped()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container
            ->register(DummyHandler::class)
            ->addTag('messenger.message_handler', ['sign' => true])
        ;

        $container
            ->register(DummyCommandHandler::class)
            ->addTag('messenger.message_handler', ['sign' => true])
        ;

        $this->registerSigningSerializers($container);

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);

        $this->assertSame([DummyMessage::class, DummyCommand::class], $container->getDefinition('.messenger.signing_serializer.message_types')->getArgument(2));
    }

    public function testAHandlerThatRequiresASignatureCannotBeBoundToATransportThatDoesNotSignEveryMessage()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async', 'sign' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid handler service "%s": it requires a signature, so the "async" transport that its "transport" option refers to must sign every message; set the "sign" option of that transport to true.', DummyHandler::class));

        (new MessengerPass())->process($container);
    }

    public function testAHandlerThatRequiresASignatureCannotBeBoundToATransportThatIsNotConsumableButDoesNotSignEveryMessage()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async', 'is_consumable' => false]);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async', 'sign' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid handler service "%s": it requires a signature, so the "async" transport that its "transport" option refers to must sign every message; set the "sign" option of that transport to true.', DummyHandler::class));

        (new MessengerPass())->process($container);
    }

    public function testAHandlerThatRequiresASignatureCanBeBoundToATransportThatSignsEveryMessageOrHandlesThemInThisProcess()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async', 'sign' => true]);
        $container->register('messenger.transport.sync', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'sync', 'is_sync' => true, 'is_consumable' => false]);
        $container->register('app.async_handler', DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'async', 'sign' => true]);
        $container->register('app.sync_handler', DummyHandler::class)->addTag('messenger.message_handler', ['transport' => 'sync', 'sign' => true]);

        (new MessengerPass())->process($container);

        $this->assertSame([DummyMessage::class => ['async', 'sync']], $container->getDefinition('messenger.senders_locator')->getArgument(0));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testRoutingAMessageWhoseHandlerRequiresASignatureToATransportThatDoesNotSignEveryMessageIsDeprecated()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([DummyMessage::class => ['async']]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['sign' => true]);

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: Routing message "%s" to the "async" transport is deprecated. A handler of this message requires a signature, but the transport does not sign every message. Set the "sign" option of the transport to true, or the handler will refuse these messages in 9.0.', DummyMessage::class));

        (new MessengerPass())->process($container);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testRoutingAChildOfAMessageWhoseHandlerRequiresASignatureToATransportThatDoesNotSignEveryMessageIsDeprecated()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([ChildDummyMessage::class => ['messenger.transport.async']]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['sign' => true]);

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: Routing message "%s" to the "messenger.transport.async" transport is deprecated. A handler of this message requires a signature, but the transport does not sign every message. Set the "sign" option of the transport to true, or the handler will refuse these messages in 9.0.', ChildDummyMessage::class));

        (new MessengerPass())->process($container);
    }

    public function testRoutingAMessageWhoseHandlerRequiresASignatureToATransportThatSignsEveryMessageOrHandlesItInThisProcessOrThroughAWildcardIsNotDeprecated()
    {
        $container = $this->getContainerBuilder();
        $container->register('messenger.senders_locator')->addArgument([
            DummyMessage::class => ['signed', 'sync', 'app.sender'],
            'Symfony\Component\Messenger\Tests\Fixtures\*' => ['async'],
            '*' => ['async'],
        ]);
        $container->register('messenger.transport.async', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'async']);
        $container->register('messenger.transport.signed', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'signed', 'sign' => true]);
        $container->register('messenger.transport.sync', DummyReceiver::class)->addTag('messenger.receiver', ['alias' => 'sync', 'is_sync' => true, 'is_consumable' => false]);
        $container->register(DummyHandler::class, DummyHandler::class)->addTag('messenger.message_handler', ['sign' => true]);
        $container->register(DummyCommandHandler::class, DummyCommandHandler::class)->addTag('messenger.message_handler', ['sign' => true]);

        (new MessengerPass())->process($container);

        $this->assertSame(['signed', 'sync', 'app.sender'], $container->getDefinition('messenger.senders_locator')->getArgument(0)[DummyMessage::class]);
    }

    private function registerSigningSerializers(ContainerBuilder $container): void
    {
        $container->register('messenger.signing_serializer', SigningSerializer::class)
            ->setAbstract(true)
            ->setArguments([null, 'signing-key', 'sha256', false])
        ;
        $container->register('.messenger.signing_serializer.message_types', SigningSerializer::class)
            ->setAbstract(true)
            ->setFactory([SigningSerializer::class, 'forMessageTypes'])
            ->setArguments([null, 'signing-key', [], 'sha256'])
        ;
        $container->setDefinition('.messenger.transport.async.signing_serializer', (new ChildDefinition('.messenger.signing_serializer.message_types'))
            ->replaceArgument(0, new Reference('messenger.default_serializer')));
        $container->setDefinition('.messenger.transport.signed.signing_serializer', (new ChildDefinition('messenger.signing_serializer'))
            ->replaceArgument(0, new Reference('messenger.default_serializer')));
    }

    public function testTaggedMiddlewareIsAddedBeforeSendMessage()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first', 'send_message', 'handle_message']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'tagged', 'messenger.middleware.send_message', 'messenger.middleware.handle_message'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testTaggedMiddlewareIsAddedLastWhenTheBusHasNoSendMessageMiddleware()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testTaggedMiddlewareIsAddedBeforeChainAndHandleMessageWhenTheBusDoesNotSendMessages()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first', 'chain', 'handle_message']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'tagged', 'messenger.middleware.chain', 'messenger.middleware.handle_message'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testTaggedMiddlewareIsOrderedWithBeforeAndAfter()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first', 'second', 'send_message', 'handle_message']);
        $container->register('early', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'second']);
        $container->register('late', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'after' => ['messenger.middleware.send_message']]);
        $container->register('by_class', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'App\\FirstMiddleware']);

        (new MessengerPass())->process($container);

        $this->assertSame(['by_class', 'first', 'early', 'second', 'messenger.middleware.send_message', 'late', 'messenger.middleware.handle_message'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testTaggedMiddlewareCanTargetAnAlias()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first', 'second']);
        $container->setAlias('app.second', 'second');
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);
        $container->setAlias('app.tagged', 'tagged');
        $container->setAlias('app.audit', 'app.tagged');
        $container->register('early', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'app.second']);
        $container->register('earliest', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'app.audit']);

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'early', 'second', 'earliest', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    #[IgnoreDeprecations]
    public function testTaggedMiddlewareTargetingADeprecatedAliasTriggersItsDeprecation()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first', 'second']);
        $container->setAlias('old', 'second')->setDeprecated('vendor/pkg', '1.0', 'The "%alias_id%" alias is deprecated.');
        $container->register('early', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'old']);

        $this->expectUserDeprecationMessage('Since vendor/pkg 1.0: The "old" alias is deprecated. It is being referenced by the "before" constraint of the "early" service.');

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'early', 'second'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testDeprecatedTaggedMiddlewareTargetingADeprecatedAliasTriggersNoDeprecation()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first', 'second']);
        $container->setAlias('old', 'second')->setDeprecated('vendor/pkg', '1.0', 'The "%alias_id%" alias is deprecated.');
        $container->register('early', UselessMiddleware::class)->setDeprecated('vendor/pkg', '1.0', 'The "%service_id%" service is deprecated.')->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'old']);

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'early', 'second'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testMiddlewareCanBeTaggedForSeveralBuses()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('messenger.bus.bar', MessageBusInterface::class)->addTag('messenger.bus')->setArgument(0, []);
        $container->setParameter('messenger.bus.bar.middleware', [['id' => 'second']]);
        $container->register('tagged', UselessMiddleware::class)
            ->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'first'])
            ->addTag('messenger.middleware', ['bus' => 'messenger.bus.bar']);

        (new MessengerPass())->process($container);

        $this->assertSame(['tagged', 'first'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
        $this->assertSame(['second', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.bar'));
    }

    public function testMiddlewareTaggedForAllBusesIsAddedToEachBus()
    {
        $container = $this->getContainerBuilderWithTwoBuses();
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => '*']);

        (new MessengerPass())->process($container);

        $this->assertSame(['first', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
        $this->assertSame(['second', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.bar'));
    }

    public function testATagForASpecificBusOverridesTheOneForAllBuses()
    {
        $container = $this->getContainerBuilderWithTwoBuses();
        $container->register('tagged', UselessMiddleware::class)
            ->addTag('messenger.middleware', ['bus' => '*'])
            ->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'first']);

        (new MessengerPass())->process($container);

        $this->assertSame(['tagged', 'first'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
        $this->assertSame(['second', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.bar'));
    }

    public function testMiddlewareTaggedForAllBusesKeepsItsConfiguredPosition()
    {
        $container = $this->getContainerBuilderWithTwoBuses();
        $container->setParameter('messenger.bus.foo.middleware', [['id' => 'tagged'], ['id' => 'first']]);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => '*']);

        (new MessengerPass())->process($container);

        $this->assertSame(['tagged', 'first'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
        $this->assertSame(['second', 'tagged'], $this->getBusMiddlewareIds($container, 'messenger.bus.bar'));
    }

    public function testMiddlewareTaggedForAllBusesIsIgnoredWithoutBuses()
    {
        $container = $this->getContainerBuilder('messenger.bus.foo');
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => '*']);

        (new MessengerPass())->process($container);

        $this->assertSame([], $container->getDefinition('messenger.bus.foo')->getArgument(0));
    }

    public function testTaggedMiddlewareRequiresABus()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware service "tagged": the "messenger.middleware" tag requires a "bus" attribute.');

        (new MessengerPass())->process($container);
    }

    public function testTaggedMiddlewareTargetingAnUnknownBusFails()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.bar']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware service "tagged": bus "messenger.bus.bar" specified on the tag "messenger.middleware" does not exist (known ones are: "messenger.bus.foo").');

        (new MessengerPass())->process($container);
    }

    public function testMiddlewareCannotBeBothConfiguredAndTaggedForTheSameBus()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->getDefinition('first')->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware service "first": it is both listed in the configuration of bus "messenger.bus.foo" and tagged "messenger.middleware" for it.');

        (new MessengerPass())->process($container);
    }

    public function testMiddlewareCannotBeTaggedForABusThatListsItThroughAnAlias()
    {
        $container = $this->getContainerBuilderWithMiddleware(['audit']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);
        $container->setAlias('audit', 'tagged');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware service "tagged": it is both listed in the configuration of bus "messenger.bus.foo" and tagged "messenger.middleware" for it.');

        (new MessengerPass())->process($container);
    }

    public function testMiddlewareCannotBeTaggedForABusThatListsItThroughAChainOfAliases()
    {
        $container = $this->getContainerBuilderWithMiddleware(['audit']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo']);
        $container->setAlias('app.audit', 'tagged');
        $container->setAlias('audit', 'app.audit');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware service "tagged": it is both listed in the configuration of bus "messenger.bus.foo" and tagged "messenger.middleware" for it.');

        (new MessengerPass())->process($container);
    }

    public function testMiddlewareTaggedForAllBusesKeepsThePositionConfiguredThroughAnAlias()
    {
        $container = $this->getContainerBuilderWithMiddleware(['audit', 'first']);
        $container->register('tagged', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => '*']);
        $container->setAlias('audit', 'tagged');

        (new MessengerPass())->process($container);

        $this->assertSame(['audit', 'first'], $this->getBusMiddlewareIds($container, 'messenger.bus.foo'));
    }

    public function testMiddlewareCannotBeTaggedTwiceForTheSameBus()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('tagged', UselessMiddleware::class)
            ->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo'])
            ->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'first']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid middleware service "tagged": it is tagged "messenger.middleware" more than once for bus "messenger.bus.foo".');

        (new MessengerPass())->process($container);
    }

    public function testTaggedMiddlewareCyclesAreReported()
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('a', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'b']);
        $container->register('b', UselessMiddleware::class)->addTag('messenger.middleware', ['bus' => 'messenger.bus.foo', 'before' => 'a']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot order the middleware of bus "messenger.bus.foo": cycle detected in the "before"/"after" constraints: "a" -> "b" -> "a".');

        (new MessengerPass())->process($container);
    }

    private function getContainerBuilderWithMiddleware(array $configuredIds): ContainerBuilder
    {
        $container = $this->getContainerBuilder('messenger.bus.foo');
        $container->setParameter('messenger.bus.foo.middleware', array_map(static fn ($id) => ['id' => $id], $configuredIds));
        $container->register('first', 'App\\FirstMiddleware');
        $container->register('second', 'App\\SecondMiddleware');
        $container->register('messenger.middleware.send_message', 'App\\SendMessageMiddleware');
        $container->register('messenger.middleware.chain', 'App\\ChainMiddleware');
        $container->register('messenger.middleware.handle_message', 'App\\HandleMessageMiddleware');

        return $container;
    }

    private function getContainerBuilderWithTwoBuses(): ContainerBuilder
    {
        $container = $this->getContainerBuilderWithMiddleware(['first']);
        $container->register('messenger.bus.bar', MessageBusInterface::class)->addTag('messenger.bus')->setArgument(0, []);
        $container->setParameter('messenger.bus.bar.middleware', [['id' => 'second']]);

        return $container;
    }

    private function getBusMiddlewareIds(ContainerBuilder $container, string $busId): array
    {
        return array_map('strval', $container->getDefinition($busId)->getArgument(0)->getValues());
    }

    /**
     * @return list<string> The handlers of the message in the order they run, as "service" or "service::method"
     */
    private function getHandlerIds(ContainerBuilder $container, string $message): array
    {
        return array_map(static function (Reference $descriptor) use ($container): string {
            $handler = (string) $container->getDefinition((string) $descriptor)->getArgument(0);

            if (!str_starts_with($handler, '.messenger.method_on_object_wrapper.')) {
                return $handler;
            }

            [$service, $method] = $container->getDefinition($handler)->getArgument(0);

            return $service.'::'.$method;
        }, $container->getDefinition('message_bus.messenger.handlers_locator')->getArgument(0)[$message]->getValues());
    }

    private function getContainerBuilder(string $busId = 'message_bus'): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);

        $container->register($busId, MessageBusInterface::class)->addTag('messenger.bus')->setArgument(0, []);
        if ('message_bus' !== $busId) {
            $container->setAlias('message_bus', $busId);
        }

        $container->register('messenger.receiver_locator', ServiceLocator::class)
            ->addArgument(new Reference('service_container'))
        ;

        $container->registerAttributeForAutoconfiguration(AsMessageHandler::class, static function (ChildDefinition $definition, AsMessageHandler $attribute, \ReflectionClass|\ReflectionMethod $reflector): void {
            $tagAttributes = get_object_vars($attribute);
            $tagAttributes['from_transport'] = $tagAttributes['fromTransport'];
            unset($tagAttributes['fromTransport']);
            if ($reflector instanceof \ReflectionMethod) {
                if (isset($tagAttributes['method'])) {
                    throw new LogicException(\sprintf('AsMessageHandler attribute cannot declare a method on "%s::%s()".', $reflector->class, $reflector->name));
                }
                $tagAttributes['method'] = $reflector->getName();
            }

            $definition->addTag('messenger.message_handler', $tagAttributes);
        });

        return $container;
    }

    private function assertHandlerDescriptor(ContainerBuilder $container, array $mapping, string $message, array $handlerClasses, array $options = [])
    {
        $this->assertArrayHasKey($message, $mapping);
        $this->assertCount(\count($handlerClasses), $mapping[$message]->getValues());

        foreach ($handlerClasses as $index => $class) {
            $handlerReference = $mapping[$message]->getValues()[$index];

            if (\is_array($class)) {
                $reference = [new Reference($class[0]), $class[1]];
                $options[$index] = array_merge(['method' => $class[1]], $options[$index] ?? []);
            } else {
                $reference = new Reference($class);
            }

            $definitionArguments = $container->getDefinition($handlerReference)->getArguments();

            if (\is_array($class)) {
                $methodDefinition = $container->getDefinition($definitionArguments[0]);

                $this->assertEquals(['Closure', 'fromCallable'], $methodDefinition->getFactory());
                $this->assertEquals([$reference], $methodDefinition->getArguments());
            } else {
                $this->assertEquals($reference, $definitionArguments[0]);
            }

            $this->assertEquals($options[$index] ?? [], $definitionArguments[1]);
        }
    }

    public function testFailedCommandsRegisteredWithServiceLocatorArgumentReplaced()
    {
        $globalReceiverName = 'global_failure_transport';
        $container = $this->getContainerBuilder($messageBusId = 'message_bus');

        $container->register('console.command.messenger_failed_messages_retry', FailedMessagesRetryCommand::class)
            ->setArgument(0, $globalReceiverName)
            ->setArgument(1, null)
            ->setArgument(2, new Reference($messageBusId));
        $container->register('console.command.messenger_failed_messages_show', FailedMessagesShowCommand::class)
            ->setArgument(0, $globalReceiverName)
            ->setArgument(1, null);
        $container->register('console.command.messenger_failed_messages_remove', FailedMessagesRetryCommand::class)
            ->setArgument(0, $globalReceiverName)
            ->setArgument(1, null);

        (new MessengerPass())->process($container);

        $retryDefinition = $container->getDefinition('console.command.messenger_failed_messages_retry');
        $this->assertNotNull($retryDefinition->getArgument(1));

        $showDefinition = $container->getDefinition('console.command.messenger_failed_messages_show');
        $this->assertNotNull($showDefinition->getArgument(1));

        $removeDefinition = $container->getDefinition('console.command.messenger_failed_messages_remove');
        $this->assertNotNull($removeDefinition->getArgument(1));
    }

    public function testReplacesTheSigningSerializersThatHaveNothingToSignWithTheirInnerSerializer()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container
            ->register(DummyHandler::class)
            ->addTag('messenger.message_handler')
        ;

        $this->registerSigningSerializers($container);

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);

        $this->assertFalse($container->hasDefinition('.messenger.transport.async.signing_serializer'));
        $this->assertSame('messenger.default_serializer', (string) $container->getAlias('.messenger.transport.async.signing_serializer'));
        $this->assertInstanceOf(ChildDefinition::class, $container->getDefinition('.messenger.transport.signed.signing_serializer'));
        $this->assertSame([], $container->getDefinition('.messenger.signing_serializer.message_types')->getArgument(2));
    }

    public function testAHandlerOfEveryMessageThatAsksForASignatureDoesNotMakeTransportsSignEveryMessage()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container
            ->register(MissingArgumentTypeHandler::class, MissingArgumentTypeHandler::class)
            ->addTag('messenger.message_handler', ['handles' => '*', 'sign' => true])
        ;

        $this->registerSigningSerializers($container);

        (new ResolveClassPass())->process($container);
        (new MessengerPass())->process($container);

        $this->assertSame([], $container->getDefinition('.messenger.signing_serializer.message_types')->getArgument(2));
        $this->assertSame('messenger.default_serializer', (string) $container->getAlias('.messenger.transport.async.signing_serializer'));
        $this->assertSame('messenger.signing_serializer', $container->getDefinition('.messenger.transport.signed.signing_serializer')->getParent());
    }

    public function testItRegistersTypeMappingFromMessageTag()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'my.custom.type'])
        ;

        (new MessengerPass())->process($container);

        $this->assertSame(
            ['my.custom.type' => 'App\Message\MyMessage'],
            $container->getDefinition('messenger.transport.symfony_serializer')->getArgument(3)
        );
    }

    public function testItRegistersMultipleTypeMappingsFromMessageTags()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\AbstractMessage', 'App\Message\AbstractMessage')
            ->setAbstract(true)
            ->addTag('container.excluded')
            ->addTag('messenger.message')
        ;
        $container
            ->register('App\Message\MessageA', 'App\Message\MessageA')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'type.a'])
        ;
        $container
            ->register('App\Message\MessageB', 'App\Message\MessageB')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'type.b'])
        ;

        (new MessengerPass())->process($container);

        $this->assertSame(
            ['type.a' => 'App\Message\MessageA', 'type.b' => 'App\Message\MessageB'],
            $container->getDefinition('messenger.transport.symfony_serializer')->getArgument(3)
        );
    }

    public function testItRegistersTypeMappingWithSerializedTypeNameAliases()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [
                'serializedTypeName' => 'my.custom.type',
                'serializedTypeNameAliases' => ['my.legacy.type', 'MyMessage'],
            ])
        ;

        (new MessengerPass())->process($container);

        $this->assertSame(
            [
                'my.legacy.type' => 'App\Message\MyMessage',
                'MyMessage' => 'App\Message\MyMessage',
                'my.custom.type' => 'App\Message\MyMessage',
            ],
            $container->getDefinition('messenger.transport.symfony_serializer')->getArgument(3)
        );
    }

    public function testItThrowsExceptionOnDuplicateSerializedTypeNameAlias()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The serialized type name "my.duplicate.type" is already mapped to class "App\Message\MessageA", cannot map it to "App\Message\MessageB" as well.');

        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MessageA', 'App\Message\MessageA')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'my.duplicate.type'])
        ;
        $container
            ->register('App\Message\MessageB', 'App\Message\MessageB')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [
                'serializedTypeName' => 'type.b',
                'serializedTypeNameAliases' => ['my.duplicate.type'],
            ])
        ;

        (new MessengerPass())->process($container);
    }

    public function testItThrowsExceptionOnAliasShadowingAnotherMessageClass()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The serialized type name "App\Message\MessageA" set on class "App\Message\MessageB" is the name of another message class, which uses it as its own serialized type.');

        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MessageA', 'App\Message\MessageA')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [])
        ;
        $container
            ->register('App\Message\MessageB', 'App\Message\MessageB')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [
                'serializedTypeName' => 'type.b',
                'serializedTypeNameAliases' => ['App\Message\MessageA'],
            ])
        ;

        (new MessengerPass())->process($container);
    }

    public function testItAllowsAMessageToAliasItsOwnClassName()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [
                'serializedTypeName' => 'my.custom.type',
                'serializedTypeNameAliases' => ['App\Message\MyMessage'],
            ])
        ;

        (new MessengerPass())->process($container);

        $this->assertSame(
            [
                'App\Message\MyMessage' => 'App\Message\MyMessage',
                'my.custom.type' => 'App\Message\MyMessage',
            ],
            $container->getDefinition('messenger.transport.symfony_serializer')->getArgument(3)
        );
    }

    public function testItThrowsExceptionOnNonArraySerializedTypeNameAliases()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "serializedTypeNameAliases" attribute of the "messenger.message" tag of class "App\Message\MyMessage" must be an array of strings, "string" given.');

        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [
                'serializedTypeName' => 'my.custom.type',
                'serializedTypeNameAliases' => 'my.legacy.type',
            ])
        ;

        (new MessengerPass())->process($container);
    }

    public function testItThrowsExceptionOnSerializedTypeNameAliasesWithoutSerializedTypeName()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A serialized type name must be set on class "App\Message\MyMessage" to use serialized type name aliases.');

        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeNameAliases' => ['my.legacy.type']])
        ;

        (new MessengerPass())->process($container);
    }

    public function testItIgnoresMessageTagWithoutSerializedTypeName()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [])
        ;

        (new MessengerPass())->process($container);

        $this->assertSame(
            [],
            $container->getDefinition('messenger.transport.symfony_serializer')->getArgument(3)
        );
    }

    public function testItThrowsExceptionOnDuplicateSerializedTypeName()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The serialized type name "my.duplicate.type" is already mapped to class "App\Message\MessageA", cannot map it to "App\Message\MessageB" as well.');

        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MessageA', 'App\Message\MessageA')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'my.duplicate.type'])
        ;
        $container
            ->register('App\Message\MessageB', 'App\Message\MessageB')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'my.duplicate.type'])
        ;

        (new MessengerPass())->process($container);
    }

    public function testItThrowsExceptionOnSerializedTypeNameShadowingAnotherMessageClass()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The serialized type name "App\Message\MessageA" set on class "App\Message\MessageB" is the name of another message class, which uses it as its own serialized type.');

        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MessageA', 'App\Message\MessageA')
            ->addTag('container.excluded')
            ->addTag('messenger.message', [])
        ;
        $container
            ->register('App\Message\MessageB', 'App\Message\MessageB')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'App\Message\MessageA'])
        ;

        (new MessengerPass())->process($container);
    }

    public function testItAllowsAMessageToUseItsOwnClassNameAsSerializedTypeName()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container->register('messenger.transport.symfony_serializer', Serializer::class)
            ->setArguments([null, 'json', [], []]);

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'App\Message\MyMessage'])
        ;

        (new MessengerPass())->process($container);

        $this->assertSame(
            ['App\Message\MyMessage' => 'App\Message\MyMessage'],
            $container->getDefinition('messenger.transport.symfony_serializer')->getArgument(3)
        );
    }

    public function testItDoesNotFailWhenSerializerServiceIsNotRegistered()
    {
        $container = $this->getContainerBuilder('message_bus');

        $container
            ->register('App\Message\MyMessage', 'App\Message\MyMessage')
            ->addTag('container.excluded')
            ->addTag('messenger.message', ['serializedTypeName' => 'my.custom.type'])
        ;

        // Should not throw any exception
        (new MessengerPass())->process($container);

        $this->assertFalse($container->hasDefinition('messenger.transport.symfony_serializer'));
    }
}

class DummyHandler
{
    public function __invoke(DummyMessage $message): void
    {
    }
}

class DummyHandlerWithTwoMethods
{
    public function early(DummyMessage $message): void
    {
    }

    public function late(DummyMessage $message): void
    {
    }
}

#[AsMessageHandler(before: 'a')]
class OrderedDummyHandler
{
    public function __invoke(DummyMessage $message): void
    {
    }
}

#[AsMessageHandler(fromTransport: 'async')]
class TaggedDummyBatchHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public function __invoke(DummyMessage $message, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($message, $ack);
    }

    private function process(array $jobs): void
    {
    }
}

class DummyReceiver implements ReceiverInterface
{
    public function get(): iterable
    {
        yield new Envelope(new DummyMessage('Dummy'));
    }

    public function stop(): void
    {
    }

    public function ack(Envelope $envelope): void
    {
    }

    public function reject(Envelope $envelope): void
    {
    }
}

class UndefinedMessageHandler
{
    public function __invoke(UndefinedMessage $message)
    {
    }
}

class UnionBuiltinTypeArgumentMethodHandler
{
    public function handle(string|int $message): void
    {
    }
}

#[AsMessageHandler]
class UndefinedMessageHandlerViaAttribute
{
    public function __invoke(UndefinedMessage $message)
    {
    }
}

class NotInvokableHandler
{
}

class MissingArgumentHandler
{
    public function __invoke()
    {
    }
}

class MissingArgumentTypeHandler
{
    public function __invoke($message)
    {
    }
}

class BuiltinArgumentTypeHandler
{
    public function __invoke(string $message)
    {
    }
}

#[AsMessageHandler(handles: DummyMessage::class)]
#[AsMessageHandler(handles: SecondMessage::class)]
class HandlerWithMultipleMessages
{
    public function __invoke($message)
    {
    }
}

#[AsMessageHandler(handles: SecondMessage::class, priority: 10)]
class PrioritizedHandler
{
    public function __invoke(SecondMessage $message)
    {
    }
}

#[AsMessageHandler(handles: DummyMessage::class, method: 'dummyMethod')]
#[AsMessageHandler(handles: SecondMessage::class, method: 'secondMessage', priority: 20)]
class HandlerMappingMethods
{
    public function dummyMethod(DummyMessage $message)
    {
    }

    public function secondMessage(SecondMessage $message)
    {
    }
}

#[AsMessageHandler(handles: DummyMessage::class, method: 'dummyMethod')]
class HandlerMappingWithNonExistentMethod
{
}

#[AsMessageHandler]
class HandleNoMessageHandler
{
    public function __invoke()
    {
    }
}

#[AsMessageHandler(handles: DummyMessage::class, method: 'dummyMethodForEvents', bus: 'event_bus')]
#[AsMessageHandler(handles: DummyMessage::class, method: 'dummyMethodForCommands', bus: 'command_bus')]
class HandlerOnSpecificBuses
{
    public function dummyMethodForEvents(DummyMessage $message)
    {
    }

    public function dummyMethodForCommands(DummyMessage $message)
    {
    }
}

#[AsMessageHandler(handles: DummyMessage::class, bus: 'some_undefined_bus', method: 'dummyMethodForSomeBus')]
class HandlerOnUndefinedBus
{
    public function dummyMethodForSomeBus(DummyMessage $message)
    {
    }
}

class UselessMiddleware implements MiddlewareInterface
{
    public function handle(Envelope $message, StackInterface $stack): Envelope
    {
        return $stack->next()->handle($message, $stack);
    }
}
