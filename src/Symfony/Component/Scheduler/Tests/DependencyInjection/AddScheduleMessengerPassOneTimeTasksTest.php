<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\SchedulerOneTimeTaskStoreSchemaListener;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Scheduler\DependencyInjection\AddScheduleMessengerPass;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessageHandler;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\Store\DoctrineDbalStore;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;

class AddScheduleMessengerPassOneTimeTasksTest extends TestCase
{
    public function testAServiceIsCalled()
    {
        $container = $this->createContainer();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-backfill'])
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-backfill-titles', 'method' => 'backfill', 'arguments' => ['titles']]);

        new AddScheduleMessengerPass()->process($container);

        $tasks = $this->getTasks($container);

        $this->assertSame(['2026-12-backfill', '2026-12-backfill-titles'], array_keys($tasks));
        $this->assertSame(ServiceCallMessage::class, $tasks['2026-12-backfill']->getClass());
        $this->assertSame(['app.backfill', '__invoke', []], $tasks['2026-12-backfill']->getArguments());
        $this->assertSame(['app.backfill', 'backfill', ['titles']], $tasks['2026-12-backfill-titles']->getArguments());
    }

    public function testACommandIsRun()
    {
        $container = $this->createContainer();
        $container->register(OneTimeCommand::class, OneTimeCommand::class)
            ->addTag('console.command')
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-reindex', 'arguments' => '--all']);

        new AddScheduleMessengerPass()->process($container);

        $tasks = $this->getTasks($container);

        $this->assertSame(RunCommandMessage::class, $tasks['2026-12-reindex']->getClass());
        $this->assertSame(['app:reindex --all'], $tasks['2026-12-reindex']->getArguments());
    }

    public function testTheServicesOfTheTasksCanBeCalledByTheHandler()
    {
        $container = $this->createContainer();
        $container->register('scheduler.messenger.service_call_message_handler', ServiceCallMessageHandler::class)
            ->setArguments([null]);
        $container->register('app.recurring', OneTimeService::class)
            ->addTag('scheduler.task', ['trigger' => 'every', 'frequency' => '1 hour']);
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-backfill']);

        new AddScheduleMessengerPass()->process($container);

        $locator = $container->getDefinition('scheduler.messenger.service_call_message_handler')->getArgument(0);

        $this->assertInstanceOf(Reference::class, $locator);

        $services = array_keys($container->getDefinition((string) $locator)->getArgument(0));
        sort($services);

        $this->assertSame(['app.backfill', 'app.recurring'], $services);
    }

    public function testTheHandlerIsLeftAloneWhenTheTasksOnlyRunCommands()
    {
        $container = $this->createContainer();
        $container->register('scheduler.messenger.service_call_message_handler', ServiceCallMessageHandler::class)
            ->setArguments([null]);
        $container->register(OneTimeCommand::class, OneTimeCommand::class)
            ->addTag('console.command')
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-reindex']);

        new AddScheduleMessengerPass()->process($container);

        $this->assertNull($container->getDefinition('scheduler.messenger.service_call_message_handler')->getArgument(0));
    }

    public function testATaskIsSentToItsTransports()
    {
        $container = $this->createContainer(['transports' => ['maintenance']]);
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a'])
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-b', 'transports' => 'async'])
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-c', 'transports' => ['async', 'audit']]);

        new AddScheduleMessengerPass()->process($container);

        $tasks = $this->getTasks($container);

        foreach (['2026-12-a' => ['maintenance'], '2026-12-b' => ['async'], '2026-12-c' => ['async', 'audit']] as $id => $transports) {
            $this->assertSame(Envelope::class, $tasks[$id]->getClass());
            $this->assertSame(ServiceCallMessage::class, $tasks[$id]->getArgument(0)->getClass());

            $stamps = $tasks[$id]->getArgument(1);

            $this->assertCount(1, $stamps);
            $this->assertSame(TransportNamesStamp::class, $stamps[0]->getClass());
            $this->assertSame([$transports], $stamps[0]->getArguments());
        }
    }

    public function testATaskFollowsTheRoutingOfMessengerWhenNoTransportIsSet()
    {
        $container = $this->createContainer();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a', 'transports' => null]);

        new AddScheduleMessengerPass()->process($container);

        $this->assertSame(ServiceCallMessage::class, $this->getTasks($container)['2026-12-a']->getClass());
    }

    public function testStampsAreAddedToTheMessage()
    {
        $container = $this->createContainer();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a', 'transports' => 'async', 'stamps' => [DelayStamp::class => 5000]]);

        new AddScheduleMessengerPass()->process($container);

        $stamps = $this->getTasks($container)['2026-12-a']->getArgument(1);

        $this->assertCount(2, $stamps);
        $this->assertSame(DelayStamp::class, $stamps[0]->getClass());
        $this->assertSame([5000], $stamps[0]->getArguments());
        $this->assertSame(TransportNamesStamp::class, $stamps[1]->getClass());
    }

    public function testATaskOfAnotherEnvironmentIsNotDeclared()
    {
        $container = $this->createContainer();
        $container->setParameter('kernel.environment', 'prod');
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a', 'env' => 'prod'])
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-b', 'env' => ['dev', 'test']])
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-c', 'env' => []]);

        new AddScheduleMessengerPass()->process($container);

        $this->assertSame(['2026-12-a', '2026-12-c'], array_keys($this->getTasks($container)));
    }

    public function testAnIdCanBeSharedByTasksOfDifferentEnvironments()
    {
        $container = $this->createContainer();
        $container->setParameter('kernel.environment', 'prod');
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a', 'env' => 'prod', 'arguments' => ['all']])
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a', 'env' => 'dev', 'arguments' => ['sample']]);

        new AddScheduleMessengerPass()->process($container);

        $this->assertSame(['app.backfill', '__invoke', ['all']], $this->getTasks($container)['2026-12-a']->getArguments());
    }

    public function testAnIdCannotBeDeclaredTwice()
    {
        $container = $this->createContainer();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a']);
        $container->register('app.reindex', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('One-time task "2026-12-a" is declared more than once, by service "app.backfill" and by service "app.reindex": give each task its own id.');

        new AddScheduleMessengerPass()->process($container);
    }

    #[DataProvider('provideInvalidIds')]
    public function testAnIdIsRequired(array $tagAttributes, string $expectedMessage)
    {
        $container = $this->createContainer();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', $tagAttributes);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new AddScheduleMessengerPass()->process($container);
    }

    public static function provideInvalidIds(): iterable
    {
        yield 'missing' => [[], 'Tag "scheduler.one_time_task" is missing attribute "id" on service "app.backfill".'];
        yield 'empty' => [['id' => ''], 'Invalid one-time task on service "app.backfill": the "id" must be a non-empty string of 190 characters at most, got "".'];
        yield 'too long' => [['id' => str_repeat('a', 191)], 'Invalid one-time task on service "app.backfill": the "id" must be a non-empty string of 190 characters at most'];
        yield 'not a string' => [['id' => 20261206], 'Invalid one-time task on service "app.backfill": the "id" must be a non-empty string of 190 characters at most, got "int".'];
    }

    public function testAnInvalidMethodIsRejected()
    {
        $container = $this->createContainer();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a', 'method' => 'missing']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Invalid task service "app.backfill": method "%s::missing()" does not exist.', OneTimeService::class));

        new AddScheduleMessengerPass()->process($container);
    }

    public function testDeclaringATaskRequiresOneTimeTasksToBeEnabled()
    {
        $container = new ContainerBuilder();
        $container->register('app.backfill', OneTimeService::class)
            ->addTag('scheduler.one_time_task', ['id' => '2026-12-a']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Service "app.backfill" declares a one-time task but one-time tasks are not enabled: set the "scheduler.one_time_tasks" option to true.');

        new AddScheduleMessengerPass()->process($container);
    }

    public function testOneTimeTasksRequireMessenger()
    {
        $container = $this->createContainer();
        $container->register('scheduler.messenger_transport_factory');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('One-time tasks cannot be enabled as the Messenger component is not enabled.');

        new AddScheduleMessengerPass()->process($container);
    }

    public function testTheConfiguredStoreIsUsed()
    {
        $container = $this->createContainer();

        new AddScheduleMessengerPass()->process($container);

        $this->assertSame('app.store', (string) $container->getAlias('scheduler.one_time_task.store'));
        $this->assertFalse($container->hasDefinition('scheduler.one_time_task.doctrine_schema_listener'));
        $this->assertSame([], $this->getTasks($container));
    }

    #[DataProvider('provideConnections')]
    public function testTheTasksAreStoredInTheDatabaseByDefault(?string $connection, string $expectedConnectionId)
    {
        $container = $this->createContainer(['store' => null, 'connection' => $connection, 'table_name' => 'app_one_time_tasks']);
        $container->register($expectedConnectionId);

        new AddScheduleMessengerPass()->process($container);

        $store = $container->getDefinition('scheduler.one_time_task.store');

        $this->assertSame(DoctrineDbalStore::class, $store->getClass());
        $this->assertEquals([new Reference($expectedConnectionId), 'app_one_time_tasks'], $store->getArguments());
        $this->assertSame(class_exists(SchedulerOneTimeTaskStoreSchemaListener::class), $container->hasDefinition('scheduler.one_time_task.doctrine_schema_listener'));
    }

    public static function provideConnections(): iterable
    {
        yield 'default connection' => [null, 'database_connection'];
        yield 'named connection' => ['reporting', 'doctrine.dbal.reporting_connection'];
    }

    public function testTheSchemaListenerAddsTheTableOfTheStore()
    {
        if (!class_exists(SchedulerOneTimeTaskStoreSchemaListener::class)) {
            $this->markTestSkipped('The Doctrine bridge is not installed.');
        }

        $container = $this->createContainer(['store' => null]);
        $container->register('database_connection');

        new AddScheduleMessengerPass()->process($container);

        $listener = $container->getDefinition('scheduler.one_time_task.doctrine_schema_listener');

        $this->assertSame(SchedulerOneTimeTaskStoreSchemaListener::class, $listener->getClass());
        $this->assertEquals([new Reference('scheduler.one_time_task.store')], $listener->getArguments());
        $this->assertSame([['event' => 'postGenerateSchema']], $listener->getTag('doctrine.event_listener'));
    }

    public function testAStoreIsRequired()
    {
        $container = $this->createContainer(['store' => null]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('One-time tasks need a store to remember the tasks that ran: set the "scheduler.one_time_tasks.store" option');

        new AddScheduleMessengerPass()->process($container);
    }

    public function testTheConnectionMustExist()
    {
        $container = $this->createContainer(['store' => null, 'connection' => 'reporting']);
        $container->register('database_connection');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "reporting" Doctrine DBAL connection set in the "scheduler.one_time_tasks.connection" option does not exist.');

        new AddScheduleMessengerPass()->process($container);
    }

    public function testTheListenerIsDroppedWithoutEventDispatcher()
    {
        $container = $this->createContainer();
        $container->register('scheduler.one_time_task.listener');

        new AddScheduleMessengerPass()->process($container);

        $this->assertFalse($container->hasDefinition('scheduler.one_time_task.listener'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createContainer(array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('.scheduler.one_time_tasks', $config + ['enabled' => true, 'store' => 'app.store', 'connection' => null, 'table_name' => 'scheduler_one_time_tasks', 'transports' => []]);
        $container->register('app.store', InMemoryStore::class);
        $container->register('scheduler.one_time_task.runner', OneTimeTaskRunner::class)
            ->setArguments([null, new Reference('scheduler.one_time_task.store'), new Reference('messenger.default_bus'), new Reference('clock')]);

        return $container;
    }

    /**
     * @return array<string, Definition>
     */
    private function getTasks(ContainerBuilder $container): array
    {
        return $container->getDefinition('scheduler.one_time_task.runner')->getArgument(0);
    }
}

class OneTimeService
{
    public function __invoke(): void
    {
    }

    public function backfill(string $column): void
    {
    }
}

#[AsCommand(name: 'app:reindex')]
class OneTimeCommand extends Command
{
}
