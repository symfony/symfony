<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventConsumedEvent;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventUnhandledEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\RequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;
use Symfony\Component\Webhook\Exception\InvalidArgumentException;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Subscriber;
use Symfony\Component\Webhook\Tests\Fixtures\RecordingWebhookBus;
use Symfony\Component\Webhook\Tests\Fixtures\TestConsumer;
use Symfony\Component\Webhook\Tests\Fixtures\TestRequestParser;
use Symfony\Component\Webhook\WebhookBundle;

class WebhookBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        // tearDown() cleans up whatever setUp() named, so skip only once the path is known
        $this->varDir = sys_get_temp_dir().'/sf_webhook_bundle_test';

        if (!class_exists(MessengerBundle::class)) {
            // the controller dispatches to a message bus, which only MessengerBundle provides
            $this->markTestSkipped('The installed Messenger component ships no bundle.');
        }
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testIncomingWebhooksUseTheRoutingBusOrTheConfiguredDefault()
    {
        $kernel = new TestWebhookKernel('routing_buses', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();
        $controller = $container->get('webhook.controller');

        foreach (['priority', 'default'] as $type) {
            $request = Request::create('/webhook/'.$type, 'POST', [], [], [], ['HTTP_X_SECRET' => 'the-secret'], '{"foo":"bar"}');
            $this->assertSame(202, $controller->handle($type, $request)->getStatusCode());
        }

        $priorityMessages = $container->get('test.priority_bus')->messages;
        $defaultMessages = $container->get('test.fallback_bus')->messages;
        $this->assertCount(1, $priorityMessages);
        $this->assertCount(1, $defaultMessages);
        $this->assertSame('priority', $priorityMessages[0]->getType());
        $this->assertSame('default', $defaultMessages[0]->getType());
        $this->assertSame(['foo' => 'bar'], $priorityMessages[0]->getEvent()->getPayload());
    }

    public function testIncomingWebhooksReachTheirConsumer()
    {
        $kernel = new TestWebhookKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $request = Request::create('/webhook/test', 'POST', server: ['HTTP_X_SECRET' => 'the-secret'], content: '{"foo":"bar"}');
        $response = $container->get('webhook.controller')->handle('test', $request);

        $this->assertSame(202, $response->getStatusCode());

        $events = $container->get('test.consumer')->events;
        $this->assertCount(1, $events);
        $this->assertSame('parsed', $events[0]->getName());
        $this->assertSame(['foo' => 'bar'], $events[0]->getPayload());
    }

    public function testListenersAreToldAboutAcceptedWebhooks()
    {
        $kernel = new TestWebhookKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $request = Request::create('/webhook/test', 'POST', [], [], [], ['HTTP_X_SECRET' => 'the-secret'], '{"foo":"bar"}');
        $container->get('webhook.controller')->handle('test', $request);

        $events = $container->get('test.listener')->events;
        $this->assertCount(1, $events);
        $this->assertSame('test', $events[0]->getType());
        $this->assertSame($request, $events[0]->getRequest());
    }

    public function testWebhooksAreSentWithSignedHeaders()
    {
        $kernel = new TestWebhookKernel('send', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $container->get('test.webhook.transport')->send(new Subscriber('https://example.com/hook', 'the-secret'), new RemoteEvent('the-event', 'the-id', ['foo' => 'bar']));

        $options = $container->get('test.mock_response')->getRequestOptions();
        $headers = [];
        foreach ($options['headers'] as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $headers[strtolower($name)] = $value;
        }

        $this->assertSame('the-event', $headers['webhook-event']);
        $this->assertSame('the-id', $headers['webhook-id']);
        $this->assertSame('{"foo":"bar"}', $options['body']);
        $this->assertSame('sha256='.hash_hmac('sha256', 'the-eventthe-id{"foo":"bar"}', 'the-secret'), $headers['webhook-signature']);
    }

    public function testNothingIsRegisteredWhenDisabled()
    {
        $container = new ContainerBuilder();
        new WebhookBundle()->getContainerExtension()->load([['enabled' => false]], $container);

        $this->assertFalse($container->hasDefinition('webhook.controller'));
        $this->assertFalse($container->hasDefinition('webhook.transport'));
        $this->assertFalse($container->hasDefinition('webhook.request_parser'));
    }

    public function testRoutingEntriesUseTheRequestParserOfTheComponentByDefault()
    {
        $container = new ContainerBuilder();
        new WebhookBundle()->getContainerExtension()->load([['routing' => ['payments' => ['secret' => 'the-secret']]]], $container);

        $this->assertEquals(['payments' => ['parser' => new Reference('webhook.request_parser'), 'secret' => 'the-secret']], $container->getDefinition('webhook.controller')->getArgument(0));
    }

    public function testTestsCanSignIncomingWebhooks()
    {
        $kernel = new TestWebhookKernel('test_services', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $request = $container->get('webhook.test.request_factory')->createRequest('/webhook/test', 'test', 'order.paid', ['order' => 42]);
        $response = $container->get('webhook.controller')->handle('test', $request);

        $this->assertSame(202, $response->getStatusCode());

        $events = $container->get('test.consumer')->events;
        $this->assertCount(1, $events);
        $this->assertSame('order.paid', $events[0]->getName());
        $this->assertSame(['order' => 42], $events[0]->getPayload());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot sign webhooks of type "custom": only the routing entries that use the generic request parser of the Webhook component can be signed ("test"). Create the requests of the other entries by hand.');

        $container->get('webhook.test.request_factory')->createRequest('/webhook/custom', 'custom', 'order.paid');
    }

    public function testTestsCanSeeTheSentWebhooks()
    {
        $kernel = new TestWebhookKernel('test_services', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();
        $subscriber = new Subscriber('https://example.com/hook', 'the-secret');
        $event = new RemoteEvent('the-event', 'the-id', ['foo' => 'bar']);

        $container->get('test.webhook.transport')->send($subscriber, $event);

        $this->assertEquals([new SendWebhookMessage($subscriber, $event)], $container->get('test.webhook.traceable_transport')->getSentWebhooks());
        $this->assertSame('{"foo":"bar"}', $container->get('test.mock_response')->getRequestOptions()['body']);
    }

    public function testTheTestServicesAreRemovedOutsideOfTests()
    {
        $container = new ContainerBuilder();
        new WebhookBundle()->getContainerExtension()->load([[]], $container);

        new RemoveMissingDependenciesPass()->process($container);

        $this->assertTrue($container->hasDefinition('webhook.transport'));
        $this->assertFalse($container->hasDefinition('webhook.transport.traceable'));
        $this->assertFalse($container->hasDefinition('webhook.test.request_factory'));
    }

    public function testTheDataCollectorIsOnlyRegisteredWithTheProfiler()
    {
        $container = new ContainerBuilder();
        new WebhookBundle()->getContainerExtension()->load([[]], $container);
        new RemoveMissingDependenciesPass()->process($container);

        $this->assertFalse($container->hasDefinition('webhook.inbound_data_collector'));
        $this->assertFalse($container->hasDefinition('webhook.outbound_data_collector'));

        $container = new ContainerBuilder();
        $container->register('profiler', \stdClass::class);
        new WebhookBundle()->getContainerExtension()->load([[]], $container);
        new RemoveMissingDependenciesPass()->process($container);

        $this->assertTrue($container->hasDefinition('webhook.inbound_data_collector'));
        $this->assertSame([['template' => '@WebProfiler/Collector/outbound_webhook.html.twig', 'id' => 'outbound_webhook']], $container->getDefinition('webhook.outbound_data_collector')->getTag('data_collector'));
        $this->assertSame([['template' => '@WebProfiler/Collector/inbound_webhook.html.twig', 'id' => 'inbound_webhook']], $container->getDefinition('webhook.inbound_data_collector')->getTag('data_collector'));
        $this->assertSame([
            ['event' => WebhookReceivedEvent::class, 'method' => 'onReceived'],
            ['event' => WebhookRejectedEvent::class, 'method' => 'onRejected'],
            ['event' => RemoteEventConsumedEvent::class, 'method' => 'onConsumed'],
            ['event' => RemoteEventUnhandledEvent::class, 'method' => 'onUnhandled'],
        ], $container->getDefinition('webhook.inbound_data_collector')->getTag('kernel.event_listener'));
    }

    public function testTheDataCollectorIsResetEvenWhenTheProfilerIsNotInitialized()
    {
        $kernel = new TestWebhookKernel('profiler', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $collector = $container->get('test.webhook.inbound_data_collector');
        $container->get('event_dispatcher')->dispatch(new WebhookRejectedEvent('test', 'abc', new Request(), new RejectWebhookException(401, 'Invalid signature.')));
        $collector->lateCollect();
        $this->assertCount(1, $collector->getDeliveries());

        $container->get('services_resetter')->reset();
        $collector->lateCollect();

        $this->assertFalse($container->initialized('profiler'));
        $this->assertSame([], $collector->getDeliveries());
    }

    public function testTheProfilerRecordsOutboundAttemptsWithoutThePayloadOrCredentials()
    {
        $kernel = new TestWebhookKernel('profiler', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $subscriber = new Subscriber('https://user:password@example.org/private-path?token=private-token', 'private-secret');
        $container->get('test.webhook.transport')->send($subscriber, new RemoteEvent('order.paid', 'evt-1', ['data' => 'private-data']));

        $collector = $container->get('test.webhook.outbound_data_collector');
        $collector->lateCollect();
        $this->assertSame('outbound_webhook', $collector->getName());
        $this->assertSame([['name' => 'order.paid', 'id' => 'evt-1', 'host' => 'example.org']], $collector->getAttempts());
        $this->assertStringNotContainsString('private-', serialize($collector));

        $container->get('services_resetter')->reset();
        $collector->lateCollect();
        $this->assertSame([], $collector->getAttempts());
    }

    public function testTheRequestParserIsAutowiredByTarget()
    {
        $container = new ContainerBuilder();
        new WebhookBundle()->getContainerExtension()->load([[]], $container);
        $container->register('test.consumer', WebhookConsumer::class)->setAutowired(true);

        new AutowirePass()->process($container);

        $this->assertSame(RequestParser::class, $container->findDefinition((string) $container->getDefinition('test.consumer')->getArgument(0))->getClass());
        $this->assertTrue($container->getAlias(RequestParser::class)->isDeprecated());
    }
}

class TestWebhookKernel extends AbstractKernel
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
        yield new WebhookBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        if ('test_services' === $this->environment) {
            $container->extension('webhook', [
                'routing' => [
                    'test' => ['secret' => 'the-secret'],
                    'custom' => ['service' => 'test.request_parser', 'secret' => 'the-secret'],
                ],
            ]);

            $container->services()
                ->set('test.service_container', \stdClass::class)
                ->alias('test.webhook.traceable_transport', 'webhook.transport.traceable')->public()
            ;
        } elseif ('routing_buses' === $this->environment) {
            $container->parameters()->set('env(TEST_WEBHOOK_PRIORITY_BUS)', 'test.priority_bus');
            $container->extension('webhook', [
                'message_bus' => 'test.fallback_bus',
                'routing' => [
                    'priority' => ['service' => 'test.request_parser', 'secret' => 'the-secret', 'message_bus' => '%env(TEST_WEBHOOK_PRIORITY_BUS)%'],
                    'default' => ['service' => 'test.request_parser', 'secret' => 'the-secret'],
                ],
            ]);
            $container->services()
                ->set('test.priority_bus', RecordingWebhookBus::class)->public()
                ->set('test.fallback_bus', RecordingWebhookBus::class)->public()
            ;
        } else {
            $container->extension('webhook', [
                'routing' => [
                    'test' => ['service' => 'test.request_parser', 'secret' => 'the-secret'],
                ],
            ]);
        }

        if ('profiler' === $this->environment) {
            $container->services()
                ->set('profiler', \stdClass::class)->public()
                ->alias('test.webhook.outbound_data_collector', 'webhook.outbound_data_collector')->public()
                ->alias('test.webhook.inbound_data_collector', 'webhook.inbound_data_collector')->public()
            ;
        }

        $container->services()
            ->set('test.request_parser', TestRequestParser::class)
            ->set('test.consumer', TestConsumer::class)->autoconfigure()->public()
            ->set('test.listener', WebhookListener::class)->autoconfigure()->public()
            ->set('test.mock_response', MockResponse::class)->public()
            ->set('http_client', MockHttpClient::class)->args([new Reference('test.mock_response')])
            ->alias('test.webhook.transport', 'webhook.transport')->public()
        ;
    }
}

class WebhookConsumer
{
    public function __construct(
        #[Target('webhook')] public RequestParserInterface $parser,
    ) {
    }
}

class WebhookListener
{
    public array $events = [];

    #[AsEventListener]
    public function onReceived(WebhookReceivedEvent $event): void
    {
        $this->events[] = $event;
    }
}
