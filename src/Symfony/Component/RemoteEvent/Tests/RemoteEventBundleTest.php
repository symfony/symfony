<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\Exception\LogicException;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventHandler;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventConsumedEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\RemoteEvent\RemoteEventBundle;
use Symfony\Component\RemoteEvent\Tests\Fixtures\TestConsumer;

class RemoteEventBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/sf_remote_event_bundle_test';
    }

    protected function tearDown(): void
    {
        PriorityTrackingConsumer::$order = [];
        (new Filesystem())->remove($this->varDir);
    }

    public function testConsumersAreWiredToTheMessengerHandler()
    {
        $kernel = new TestRemoteEventKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $handler = $container->get('test.remote_event.messenger.handler');
        $this->assertInstanceOf(ConsumeRemoteEventHandler::class, $handler);

        $event = new RemoteEvent('name', 'id', ['payload']);
        $handler(new ConsumeRemoteEventMessage('test', $event));

        $this->assertSame([$event], $container->get('test.consumer')->events);
        $this->assertSame([$event], $container->get('test.consumer.default_1')->events);
        $this->assertSame([$event], $container->get('test.consumer.default_2')->events);
        $this->assertSame([$event], $container->get('test.consumer.high')->events);
        $this->assertSame([$event], $container->get('test.consumer.low')->events);
        $this->assertSame(['high', 'default_1', 'default_2', 'low'], PriorityTrackingConsumer::$order);

        $otherEvent = new RemoteEvent('other_name', 'other_id', ['payload']);
        $handler(new ConsumeRemoteEventMessage('other', $otherEvent));

        $this->assertSame([$event, $otherEvent], $container->get('test.consumer.low')->events);
    }

    public function testConsumersAreIndexedByAsTaggedItem()
    {
        $kernel = new TestRemoteEventKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();
        $handler = $container->get('test.remote_event.messenger.handler');

        $event = new RemoteEvent('name', 'id', ['payload']);
        $handler(new ConsumeRemoteEventMessage('orders', $event));

        $this->assertSame([$event], $container->get('orders.consumer')->events);
        $this->assertSame([$event], $container->get('orders.consumer.high')->events);
        $this->assertSame(['orders_high', 'orders'], PriorityTrackingConsumer::$order);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unable to find a consumer for message of type "orders.consumer".');

        $handler(new ConsumeRemoteEventMessage('orders.consumer', $event));
    }

    public function testConsumersAreIndexedByServiceIdByDefault()
    {
        $kernel = new TestRemoteEventKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $event = new RemoteEvent('name', 'id', ['payload']);
        $container->get('test.remote_event.messenger.handler')(new ConsumeRemoteEventMessage('plain.consumer', $event));

        $this->assertSame([$event], $container->get('plain.consumer')->events);
    }

    public function testTheHandlerDispatchesThroughTheEventDispatcher()
    {
        $kernel = new TestRemoteEventKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $consumed = [];
        $container->get('event_dispatcher')->addListener(RemoteEventConsumedEvent::class, static function (RemoteEventConsumedEvent $event) use (&$consumed) {
            $consumed[] = $event->getEvent();
        });

        $event = new RemoteEvent('name', 'id', ['payload']);
        $container->get('test.remote_event.messenger.handler')(new ConsumeRemoteEventMessage('other', $event));

        $this->assertSame([$event], $consumed);
    }

    public function testTheHandlerIsNotRegisteredWhenDisabled()
    {
        $container = new ContainerBuilder();
        new RemoteEventBundle()->getContainerExtension()->load([['enabled' => false]], $container);

        $this->assertFalse($container->hasDefinition('remote_event.messenger.handler'));
    }
}

class TestRemoteEventKernel extends AbstractKernel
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
        yield new RemoteEventBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->services()
            ->set('test.consumer', TestConsumer::class)->autoconfigure()->public()
            ->set('orders.consumer', OrderConsumer::class)->autoconfigure()->tag('remote_event.consumer')->public()
            ->set('orders.consumer.high', HighPriorityOrderConsumer::class)->autoconfigure()->tag('remote_event.consumer')->public()
            ->set('plain.consumer', TestConsumer::class)->tag('remote_event.consumer')->public()
            ->set('event_dispatcher', EventDispatcher::class)->public()
            ->set('test.consumer.low', LowPriorityTestConsumer::class)->autoconfigure()->public()
            ->set('test.consumer.default_1', FirstDefaultPriorityTestConsumer::class)->autoconfigure()->public()
            ->set('test.consumer.default_2', SecondDefaultPriorityTestConsumer::class)->autoconfigure()->public()
            ->set('test.consumer.high', HighPriorityTestConsumer::class)->autoconfigure()->public()
            ->alias('test.remote_event.messenger.handler', 'remote_event.messenger.handler')->public()
        ;
    }
}

abstract class PriorityTrackingConsumer implements ConsumerInterface
{
    public static array $order = [];
    public array $events = [];

    abstract protected function getLabel(): string;

    public function consume(RemoteEvent $event): void
    {
        self::$order[] = $this->getLabel();
        $this->events[] = $event;
    }
}

#[AsRemoteEventConsumer('test', priority: 10)]
class HighPriorityTestConsumer extends PriorityTrackingConsumer
{
    protected function getLabel(): string
    {
        return 'high';
    }
}

#[AsRemoteEventConsumer('test')]
class FirstDefaultPriorityTestConsumer extends PriorityTrackingConsumer
{
    protected function getLabel(): string
    {
        return 'default_1';
    }
}

#[AsRemoteEventConsumer('test')]
class SecondDefaultPriorityTestConsumer extends PriorityTrackingConsumer
{
    protected function getLabel(): string
    {
        return 'default_2';
    }
}

#[AsRemoteEventConsumer('test', priority: -10)]
#[AsRemoteEventConsumer('other')]
class LowPriorityTestConsumer extends PriorityTrackingConsumer
{
    protected function getLabel(): string
    {
        return 'low';
    }
}

#[AsTaggedItem(index: 'orders')]
class OrderConsumer extends PriorityTrackingConsumer
{
    protected function getLabel(): string
    {
        return 'orders';
    }
}

#[AsTaggedItem(index: 'orders', priority: 10)]
class HighPriorityOrderConsumer extends PriorityTrackingConsumer
{
    protected function getLabel(): string
    {
        return 'orders_high';
    }
}
