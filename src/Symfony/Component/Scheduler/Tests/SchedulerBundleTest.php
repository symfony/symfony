<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\TransportFactory;
use Symfony\Component\Scheduler\Command\DebugCommand;
use Symfony\Component\Scheduler\Command\DebugOneTimeTasksCommand;
use Symfony\Component\Scheduler\Command\RunOneTimeTasksCommand;
use Symfony\Component\Scheduler\EventListener\OneTimeTaskListener;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskMiddleware;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskStamp;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore as InMemoryOneTimeTaskStore;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\SchedulerBundle;
use Symfony\Component\Scheduler\Tests\Fixtures\AttributeOneTimeTask;
use Symfony\Component\Scheduler\Tests\Fixtures\AttributeScheduleProvider;
use Symfony\Component\Scheduler\Tests\Fixtures\AttributeTask;
use Symfony\Component\Scheduler\Tests\Fixtures\AttributeTaskWithStamps;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

class SchedulerBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/sf_scheduler_bundle_test';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testSchedulesAreExposedAsMessengerTransports()
    {
        $kernel = new TestSchedulerKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertInstanceOf(SchedulerTransport::class, $container->get('test.attributes_transport'));
        $this->assertInstanceOf(SchedulerTransport::class, $container->get('test.default_transport'));
        $this->assertInstanceOf(DebugCommand::class, $container->get('test.debug_command'));
        $this->assertInstanceOf(ArrayAdapter::class, $container->get('test.cache'));
    }

    public function testScheduledTransportsAreRegisteredWhenMessengerBundleComesFirst()
    {
        $kernel = new TestSchedulerWithMessengerBundleKernel('test', true, $this->varDir);
        $kernel->boot();
        $receivers = $kernel->getContainer()->get('test.receiver_locator');

        $this->assertTrue($receivers->has('scheduler_default'));
        $this->assertInstanceOf(SchedulerTransport::class, $receivers->get('scheduler_default'));
        $this->assertTrue($receivers->has('scheduler_attributes'));
        $this->assertInstanceOf(SchedulerTransport::class, $receivers->get('scheduler_attributes'));
    }

    public function testSchedulesAreStatelessByDefault()
    {
        $kernel = new TestSchedulerKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        foreach (['test.default_schedule', 'test.attributes_schedule'] as $id) {
            $schedule = $container->get($id)->getSchedule();

            $this->assertNull($schedule->getState());
            $this->assertNull($schedule->getLock());
            $this->assertFalse($schedule->shouldProcessOnlyLastMissedRun());
        }
    }

    public function testConfiguredScheduleIsStatefulAndLocked()
    {
        $kernel = new TestSchedulerKernel('test', true, $this->varDir, [
            'schedules' => [
                'default' => [
                    'cache_pool' => 'cache.scheduler',
                    'lock_factory' => 'lock.factory',
                    'process_only_last_missed_run' => true,
                ],
                'attributes' => [
                    'cache_pool' => 'cache.scheduler',
                ],
            ],
        ]);
        $kernel->boot();
        $container = $kernel->getContainer();

        $schedule = $container->get('test.default_schedule')->getSchedule();
        $this->assertInstanceOf(Schedule::class, $schedule);
        $this->assertCount(1, $schedule->getRecurringMessages());
        $this->assertSame($container->get('test.cache'), $schedule->getState());
        $this->assertTrue($schedule->shouldProcessOnlyLastMissedRun());

        $lock = $container->get('test.lock_factory')->createLock('scheduler_default');
        $this->assertTrue($lock->acquire());
        $this->assertFalse($schedule->getLock()->acquire());
        $lock->release();

        $schedule = $container->get('test.attributes_schedule')->getSchedule();
        $this->assertSame($container->get('test.cache'), $schedule->getState());
        $this->assertNull($schedule->getLock());
        $this->assertFalse($schedule->shouldProcessOnlyLastMissedRun());
    }

    public function testStatefulScheduleUsesTheSchedulerCachePoolAndTheLockFactory()
    {
        $kernel = new TestSchedulerKernel('test', true, $this->varDir, [
            'schedules' => [
                'default' => ['stateful' => true],
            ],
        ]);
        $kernel->boot();
        $container = $kernel->getContainer();

        $schedule = $container->get('test.default_schedule')->getSchedule();
        $this->assertSame($container->get('test.cache'), $schedule->getState());
        $this->assertFalse($schedule->shouldProcessOnlyLastMissedRun());

        $lock = $container->get('test.lock_factory')->createLock('scheduler_default');
        $this->assertTrue($lock->acquire());
        $this->assertFalse($schedule->getLock()->acquire());
        $lock->release();
    }

    public function testTaskStampsAreDumpedWithTheContainer()
    {
        $kernel = new TestSchedulerKernel('test', true, $this->varDir);
        $kernel->boot();

        $messages = [];
        foreach ($kernel->getContainer()->get('test.stamped_schedule')->getSchedule()->getRecurringMessages() as $recurringMessage) {
            $context = new MessageContext('stamped', $recurringMessage->getId(), $recurringMessage->getTrigger(), new \DateTimeImmutable());
            array_push($messages, ...$recurringMessage->getMessages($context));
        }

        [$envelope, $redispatchMessage] = $messages;

        $this->assertInstanceOf(Envelope::class, $envelope);
        $this->assertInstanceOf(ServiceCallMessage::class, $envelope->getMessage());
        $this->assertInstanceOf(DispatchAfterCurrentBusStamp::class, $envelope->last(DispatchAfterCurrentBusStamp::class));
        $this->assertSame(5000, $envelope->last(DelayStamp::class)->getDelay());

        $this->assertInstanceOf(RedispatchMessage::class, $redispatchMessage);
        $this->assertSame('async', $redispatchMessage->transportNames);
        $this->assertInstanceOf(ServiceCallMessage::class, $redispatchMessage->envelope->getMessage());
        $this->assertSame(7000, $redispatchMessage->envelope->last(DelayStamp::class)->getDelay());
    }

    public function testServicesAreDroppedWhenMessengerIsNotAvailable()
    {
        $kernel = new TestSchedulerWithoutMessengerKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertFalse($container->has('scheduler.messenger_transport_factory'));
        $this->assertFalse($container->has('scheduler.event_listener'));
        $this->assertFalse($container->has('console.command.scheduler_debug'));
        $this->assertFalse($container->has('cache.scheduler'));
    }

    public function testMessengerIsRequiredWhenASchedulerIsDeclared()
    {
        $kernel = new TestSchedulerWithoutMessengerKernel('other', true, $this->varDir, true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Scheduler support cannot be enabled as the Messenger component is not enabled.');

        $kernel->boot();
    }

    public function testNothingIsRegisteredWhenDisabled()
    {
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['enabled' => false]], $container);

        $this->assertFalse($container->hasDefinition('scheduler.messenger_transport_factory'));
        $this->assertFalse($container->hasDefinition('serializer.normalizer.scheduler_trigger'));
    }

    public function testServiceCallMessageHandlerRequiresSignature()
    {
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['enabled' => true]], $container);

        $this->assertSame([['sign' => true]], $container->getDefinition('scheduler.messenger.service_call_message_handler')->getTag('messenger.message_handler'));
    }

    public function testDebugCommandUsesTheClockService()
    {
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['enabled' => true]], $container);

        $this->assertEquals(new Reference('clock'), $container->getDefinition('console.command.scheduler_debug')->getArgument(1));
    }

    public function testOneTimeTasksAreNotEnabledByDefault()
    {
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['enabled' => true]], $container);

        $this->assertFalse($container->hasDefinition('scheduler.one_time_task.runner'));
        $this->assertFalse($container->hasDefinition('scheduler.one_time_task.listener'));
        $this->assertFalse($container->hasDefinition('scheduler.one_time_task.middleware'));
        $this->assertFalse($container->hasDefinition('console.command.scheduler_run_one_time_tasks'));
        $this->assertFalse($container->hasDefinition('console.command.scheduler_debug_one_time_tasks'));
        $this->assertFalse($container->hasParameter('.scheduler.one_time_tasks'));
    }

    public function testOneTimeTasksCanBeEnabled()
    {
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['one_time_tasks' => ['transports' => 'async']]], $container);

        $this->assertSame(OneTimeTaskRunner::class, $container->getDefinition('scheduler.one_time_task.runner')->getClass());
        $this->assertSame(OneTimeTaskListener::class, $container->getDefinition('scheduler.one_time_task.listener')->getClass());
        $this->assertTrue($container->getDefinition('scheduler.one_time_task.listener')->hasTag('kernel.event_subscriber'));
        $this->assertSame(OneTimeTaskMiddleware::class, $container->getDefinition('scheduler.one_time_task.middleware')->getClass());
        $this->assertSame([['bus' => '*']], $container->getDefinition('scheduler.one_time_task.middleware')->getTag('messenger.middleware'));
        $this->assertSame(RunOneTimeTasksCommand::class, $container->getDefinition('console.command.scheduler_run_one_time_tasks')->getClass());
        $this->assertSame(DebugOneTimeTasksCommand::class, $container->getDefinition('console.command.scheduler_debug_one_time_tasks')->getClass());
        $this->assertEquals(['enabled' => true, 'store' => null, 'connection' => null, 'table_name' => 'scheduler_one_time_tasks', 'transports' => ['async']], $container->getParameter('.scheduler.one_time_tasks'));
    }

    public function testOneTimeTasksCannotSetBothAStoreAndAConnection()
    {
        $container = new ContainerBuilder();

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "store" and "connection" options cannot be used together');

        new SchedulerBundle()->getContainerExtension()->load([['one_time_tasks' => ['store' => 'app.store', 'connection' => 'reporting']]], $container);
    }

    public function testAOneTimeTaskRunsOnce()
    {
        $kernel = new TestSchedulerWithOneTimeTasksKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $runner = $container->get('test.one_time_task_runner');
        $task = $container->get(AttributeOneTimeTask::class);

        $records = $runner->run();

        $this->assertSame(['2026-12-backfill-document-titles'], array_keys($records));
        $this->assertSame(OneTimeTaskState::Done, $records['2026-12-backfill-document-titles']->state);
        $this->assertSame(['__invoke'], $task->calls);

        $this->assertSame([], $runner->run());
        $this->assertSame(['__invoke'], $task->calls);
        $this->assertSame(OneTimeTaskState::Done, $container->get('test.one_time_task_store')->get('2026-12-backfill-document-titles')->state);
    }

    public function testTheRedeliveredMessageOfAOneTimeTaskThatIsDoneIsSkipped()
    {
        $kernel = new TestSchedulerWithOneTimeTasksKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $id = '2026-12-backfill-document-titles';
        $runner = $container->get('test.one_time_task_runner');
        $bus = $container->get('test.bus');
        $store = $container->get('test.one_time_task_store');
        $task = $container->get(AttributeOneTimeTask::class);
        $envelope = Envelope::wrap($runner->getTasks()[$id], [new OneTimeTaskStamp($id), new ReceivedStamp('async'), TrustStamp::trusted()]);

        $runner->run();

        $this->assertNull($bus->dispatch($envelope)->last(HandledStamp::class));
        $this->assertSame(['__invoke'], $task->calls);

        $store->transition($id, OneTimeTaskState::Dispatched, new \DateTimeImmutable());

        $this->assertNotNull($bus->dispatch($envelope)->last(HandledStamp::class));
        $this->assertSame(['__invoke', '__invoke'], $task->calls);
    }

    public function testDeclaringAOneTimeTaskRequiresOneTimeTasksToBeEnabled()
    {
        $kernel = new TestSchedulerWithOneTimeTasksKernel('other', true, $this->varDir, false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('declares a one-time task but one-time tasks are not enabled: set the "scheduler.one_time_tasks" option to true.');

        $kernel->boot();
    }

    public function testUseMessengerRoutingNotSetKeepsTheParameterNull()
    {
        // no deprecation is expected here: it is only triggered lazily by SchedulerTransport,
        // when a scheduled message is actually redispatched, not on every container build
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['enabled' => true]], $container);

        $this->assertNull($container->getParameter('.scheduler.use_messenger_routing'));
    }

    public function testUseMessengerRoutingResolvesEnvVars()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(SCHEDULER_USE_MESSENGER_ROUTING)', '0');
        $container->registerExtension(new SchedulerBundle()->getContainerExtension());
        $container->loadFromExtension('scheduler', [
            'use_messenger_routing' => '%env(bool:SCHEDULER_USE_MESSENGER_ROUTING)%',
        ]);

        new MergeExtensionConfigurationPass()->process($container);

        $this->assertFalse($container->getParameter('.scheduler.use_messenger_routing'));
    }

    public function testScheduleNamesWithDashesAreNotNormalized()
    {
        $container = new ContainerBuilder();
        new SchedulerBundle()->getContainerExtension()->load([['schedules' => ['my-schedule' => ['stateful' => true]]]], $container);

        $this->assertSame(['my-schedule'], array_keys($container->getParameter('.scheduler.schedules')));
    }
}

class TestSchedulerKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir, private array $schedulerConfig = [])
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new SchedulerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        if ($this->schedulerConfig) {
            $container->extension('scheduler', $this->schedulerConfig);
        }

        $services = $container->services();
        $services
            ->set('lock.factory', LockFactory::class)
                ->args([inline_service(InMemoryStore::class)])
            ->set('messenger.transport_factory', TransportFactory::class)
                ->args([[new Reference('scheduler.messenger_transport_factory')]])
            ->set('messenger.default_serializer', PhpSerializer::class)
            ->set('messenger.receiver_locator', ServiceLocator::class)
                ->args([[]])
            ->set('cache.app', ArrayAdapter::class)
            ->set(AttributeScheduleProvider::class)->autoconfigure()
            ->set(AttributeTask::class)->autoconfigure()
            ->set(AttributeTaskWithStamps::class)->autoconfigure()
            ->alias('test.attributes_transport', 'messenger.transport.scheduler_attributes')->public()
            ->alias('test.default_transport', 'messenger.transport.scheduler_default')->public()
            ->alias('test.debug_command', 'console.command.scheduler_debug')->public()
            ->alias('test.cache', 'cache.scheduler')->public()
            ->alias('test.lock_factory', 'lock.factory')->public()
            ->alias('test.default_schedule', 'scheduler.provider.default')->public()
            ->alias('test.attributes_schedule', AttributeScheduleProvider::class)->public()
            ->alias('test.stamped_schedule', 'scheduler.provider.stamped')->public()
        ;
    }
}

class TestSchedulerWithoutMessengerKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir, private bool $withSchedule = false)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new SchedulerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        if ($this->withSchedule) {
            $container->services()
                ->set(AttributeScheduleProvider::class)->autoconfigure()
            ;
        }
    }
}

class TestSchedulerWithMessengerBundleKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new MessengerBundle();
        yield new SchedulerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->services()
            ->set(AttributeScheduleProvider::class)->autoconfigure()
            ->set(AttributeTask::class)->autoconfigure()
            ->alias('test.receiver_locator', 'messenger.receiver_locator')->public()
        ;
    }
}

class TestSchedulerWithOneTimeTasksKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir, private bool $enableOneTimeTasks = true)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new MessengerBundle();
        yield new SchedulerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        if ($this->enableOneTimeTasks) {
            $container->extension('scheduler', ['one_time_tasks' => ['store' => 'test.one_time_task_store']]);
            $container->services()->alias('test.one_time_task_runner', 'scheduler.one_time_task.runner')->public();
        }

        $container->services()
            ->set('test.one_time_task_store', InMemoryOneTimeTaskStore::class)->public()
            ->alias('test.bus', 'messenger.default_bus')->public()
            ->set(AttributeOneTimeTask::class)->autoconfigure()->public()
        ;
    }
}
