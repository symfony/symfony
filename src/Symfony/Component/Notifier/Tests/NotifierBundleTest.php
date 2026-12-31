<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass as ContainerRemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Notifier\AdminRecipientsProviderInterface;
use Symfony\Component\Notifier\Bridge\Twilio\Webhook\TwilioRequestParser;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\DependencyInjection\RemoveMissingDependenciesPass;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\NotifierBundle;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\TexterInterface;
use Symfony\Component\Webhook\Client\RequestParserInterface;

class NotifierBundleTest extends TestCase
{
    private const TRANSPORTS = [
        'notification_on_failed_messages' => true,
        'chatter_transports' => ['slack' => 'null'],
        'texter_transports' => ['twilio' => 'null'],
        'channel_policy' => ['low' => ['slack'], 'high' => ['slack', 'twilio']],
        'admin_recipients' => [['email' => 'test@test.de', 'phone' => '+490815']],
    ];

    public function testTheChannelsAndTransportsAreRegistered()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger']);

        $this->assertTrue($container->hasDefinition('notifier'));
        $this->assertTrue($container->hasDefinition('chatter'));
        $this->assertTrue($container->hasDefinition('texter'));
        $this->assertTrue($container->hasDefinition('notifier.channel.chat'));
        $this->assertTrue($container->hasDefinition('notifier.channel.email'));
        $this->assertTrue($container->hasDefinition('notifier.channel.sms'));
        $this->assertTrue($container->hasDefinition('notifier.channel_policy'));
        $this->assertTrue($container->getDefinition('notifier.failed_message_listener')->hasTag('kernel.event_subscriber'));
    }

    public function testTheEmailChannelIsWiredWithTheMailerEnvelopeSender()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger']);

        $this->assertSame('sender@example.org', $container->getDefinition('notifier.channel.email')->getArgument(2));
    }

    #[DataProvider('provideEmailChannelSender')]
    public function testTheEmailChannelFallsBackToTheFromHeaderOfTheMailer(?string $envelopeSender, array $headers, ?string $expectedSender)
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.debug' => false, 'kernel.bundles' => []]));
        new NotifierBundle()->getContainerExtension()->load([self::TRANSPORTS], $container);
        $container->register('mailer.envelope_listener')->setArguments([$envelopeSender]);

        if ($headers) {
            $definition = new Definition(Headers::class);
            foreach ($headers as $name => $value) {
                $definition->addMethodCall('addHeader', [$name, $value]);
            }
            $container->register('mailer.message_listener')->setArguments([$definition]);
        }

        new RemoveMissingDependenciesPass()->process($container);

        $this->assertSame($expectedSender, $container->getDefinition('notifier.channel.email')->getArgument(2));
    }

    public static function provideEmailChannelSender(): iterable
    {
        yield 'From header' => [null, ['From' => ['Conferences <noreply@conferences.example>']], 'Conferences <noreply@conferences.example>'];
        yield 'header name is case-insensitive' => [null, ['X-Foo' => 'bar', 'from' => ['noreply@conferences.example']], 'noreply@conferences.example'];
        yield 'envelope sender wins' => ['sender@example.org', ['From' => ['noreply@conferences.example']], 'sender@example.org'];
        yield 'several From addresses' => [null, ['From' => ['a@conferences.example', 'b@conferences.example']], null];
        yield 'no From header' => [null, ['X-Foo' => 'bar'], null];
        yield 'no headers' => [null, [], null];
    }

    public function testTheEmailChannelIsDroppedWithoutAMailer()
    {
        $container = $this->load(self::TRANSPORTS, ['messenger']);

        $this->assertFalse($container->hasDefinition('notifier.channel.email'));
    }

    public function testTheFailedMessageListenerStaysUnsubscribedWithoutAMessageBus()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer']);

        $this->assertFalse($container->getDefinition('notifier.failed_message_listener')->hasTag('kernel.event_subscriber'));
    }

    public function testTheTransliterateSmsListenerIsRegisteredOnlyWhenEnabled()
    {
        $this->assertFalse($this->load(self::TRANSPORTS)->hasDefinition('notifier.transliterate_sms_listener'));

        $container = $this->load(self::TRANSPORTS + ['transliterate_sms' => true]);

        $this->assertTrue($container->getDefinition('notifier.transliterate_sms_listener')->hasTag('kernel.event_subscriber'));
    }

    public function testTheChannelsDropTheirTransportWhenABusIsRegistered()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger']);

        foreach (['notifier.channel.chat', 'notifier.channel.sms'] as $channelId) {
            $this->assertNull($container->getDefinition($channelId)->getArgument(0), $channelId);
        }
    }

    public function testTheEmailChannelKeepsTheMailerTransportsWhenABusIsRegistered()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger']);

        $this->assertEquals(new Reference('mailer.transports'), $container->getDefinition('notifier.channel.email')->getArgument(0));
    }

    public function testTheEmailChannelIsWiredWithTheEventDispatcher()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger']);

        $this->assertEquals(new Reference('event_dispatcher', ContainerInterface::IGNORE_ON_INVALID_REFERENCE), $container->getDefinition('notifier.channel.email')->getArgument(4));
    }

    public function testTheChannelsKeepTheirTransportWithoutABus()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer']);

        $this->assertNotNull($container->getDefinition('notifier.channel.chat')->getArgument(0));
    }

    public function testNamesWithDashesAreNotNormalized()
    {
        $container = $this->load([
            'chatter_transports' => ['my-chatter' => 'null'],
            'texter_transports' => ['my-texter' => 'null'],
            'channel_policy' => ['very-high' => ['chat']],
        ]);

        $this->assertSame(['my-chatter'], array_keys($container->getDefinition('chatter.transports')->getArgument(0)));
        $this->assertSame(['my-texter'], array_keys($container->getDefinition('texter.transports')->getArgument(0)));
        $this->assertSame(['very-high'], array_keys($container->getDefinition('notifier.channel_policy')->getArgument(0)));
    }

    public function testNoTransportsLeavesTheChatterAndTexterUnregistered()
    {
        $container = $this->load();

        $this->assertTrue($container->hasDefinition('notifier'));
        $this->assertFalse($container->hasDefinition('chatter'));
        $this->assertFalse($container->hasAlias(ChatterInterface::class));
        $this->assertFalse($container->hasDefinition('texter'));
        $this->assertFalse($container->hasAlias(TexterInterface::class));
    }

    public function testADisabledMessageBusLeavesTheChannelsWithoutOne()
    {
        $container = $this->load(self::TRANSPORTS + ['message_bus' => false], ['mailer', 'messenger']);

        foreach (['chatter', 'texter', 'notifier.channel.chat', 'notifier.channel.email', 'notifier.channel.sms'] as $id) {
            $this->assertNull($container->getDefinition($id)->getArgument(1), $id);
        }

        foreach (['notifier.channel.chat', 'notifier.channel.email', 'notifier.channel.sms', 'notifier.channel.push', 'notifier.channel.desktop'] as $channelId) {
            $this->assertNotNull($container->getDefinition($channelId)->getArgument(0), $channelId);
        }
    }

    public function testASpecificMessageBusIsInjectedInTheChannels()
    {
        $container = $this->load(self::TRANSPORTS + ['message_bus' => 'app.another_bus'], ['mailer', 'messenger']);

        foreach (['chatter', 'texter', 'notifier.channel.chat', 'notifier.channel.email', 'notifier.channel.sms'] as $id) {
            $this->assertEquals(new Reference('app.another_bus'), $container->getDefinition($id)->getArgument(1), $id);
        }
    }

    public function testEveryBridgeHasItsTransportFactoryRegistered()
    {
        if (!class_exists('Symfony\Bundle\FullStack')) {
            $this->markTestSkipped('This test can only run in fullstack test suites.');
        }

        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger']);

        foreach (scandir(\dirname(__DIR__).'/Bridge') as $bridge) {
            if (\in_array($bridge, ['.', '..', 'Mercure'], true) || !is_dir(\dirname(__DIR__).'/Bridge/'.$bridge)) {
                continue;
            }

            $name = strtolower(preg_replace('/(.)([A-Z])/', '$1-$2', $bridge));
            $this->assertTrue($container->hasDefinition('notifier.transport_factory.'.$name), \sprintf('Did you forget to add the "%s" transport factory to the $classToServices array in NotifierBundle?', $bridge));
        }
    }

    #[TestWith(['chatter', 'mailer', 'mailer://default?to=to@example.com&from=from@example.com'])]
    #[TestWith(['chatter', 'logger', 'logger://default'])]
    #[TestWith(['texter', 'mailer', 'mailer://default?to=to@example.com&from=from@example.com'])]
    #[TestWith(['texter', 'logger', 'logger://default'])]
    public function testTheMailerAndLoggerTransportsSendChatAndSmsMessages(string $type, string $factory, string $dsn)
    {
        $container = $this->load([$type.'_transports' => ['app' => $dsn]]);
        $container->register('mailer', Mailer::class)->setArguments([new Definition(NullTransport::class)]);
        $container->register('logger', NullLogger::class);
        $container->register('event_dispatcher', EventDispatcher::class);
        $container->getDefinition($type.'.transports')->setPublic(true);
        foreach ($container->findTaggedServiceIds($type.'.transport_factory') as $id => $tags) {
            if ('notifier.transport_factory.'.$factory !== $id) {
                $container->removeDefinition($id);
            }
        }
        $container->compile();

        $message = 'chatter' === $type ? new ChatMessage('Hello!') : new SmsMessage('0611223344', 'Hello!');

        $this->assertSame($dsn, $container->get($type.'.transports')->send($message->transport('app'))->getTransport());
    }

    public function testTheNotificationLoggerListenerIsResettable()
    {
        $container = $this->load(self::TRANSPORTS, ['mailer', 'messenger', 'test']);

        // Otherwise a worker keeps every notification it ever sent, and the
        // collector reports the ones from previous messages.
        $this->assertSame([['method' => 'reset']], $container->getDefinition('notifier.notification_logger_listener')->getTag('kernel.reset'));
    }

    #[DataProvider('provideLoggerListenerRegistration')]
    public function testTheNotificationLoggerListenerIsRegisteredOnlyForItsConsumers(array $neighbours, bool $expectedRegistered, bool $expectedGated)
    {
        $container = $this->load(self::TRANSPORTS, array_merge(['mailer', 'messenger'], $neighbours));

        $this->assertSame($expectedRegistered, $container->hasDefinition('notifier.notification_logger_listener'));

        if (!$expectedRegistered) {
            return;
        }

        $arguments = $container->getDefinition('notifier.notification_logger_listener')->getArguments();

        if ($expectedGated) {
            $this->assertEquals(new Reference('profiler.is_disabled_state_checker', ContainerInterface::NULL_ON_INVALID_REFERENCE), $arguments[0]);
        } else {
            $this->assertSame([], $arguments);
        }
    }

    public static function provideLoggerListenerRegistration(): iterable
    {
        // Nothing consumes the retained notifications, so the listener is dropped.
        yield 'neither profiler nor test' => [[], false, false];

        // The profiler consumes them, but only while it is collecting.
        yield 'profiler only' => [['profiler'], true, true];

        // The assertions read the listener directly, so it must always collect.
        yield 'test only' => [['test'], true, false];
        yield 'profiler and test' => [['profiler', 'test'], true, false];
    }

    public function testTheWebhookRequestParsersAreAutowiredByTarget()
    {
        $container = $this->load();
        $container->register('test.consumer', NotifierWebhookConsumer::class)->setAutowired(true);

        new AutowirePass()->process($container);

        $this->assertSame(TwilioRequestParser::class, $container->findDefinition((string) $container->getDefinition('test.consumer')->getArgument(0))->getClass());
        $this->assertTrue($container->getAlias(TwilioRequestParser::class)->isDeprecated());
    }

    public function testTheWebhookRequestParsersAreGivenTheClock()
    {
        $container = $this->load();
        $clock = new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE);

        foreach (['sweego', 'vonage'] as $provider) {
            $this->assertEquals($clock, $container->getDefinition('notifier.webhook.request_parser.'.$provider)->getArgument(0), $provider);
        }
    }

    public function testTheAdminRecipientsProviderIsAutowiredToTheNotifier()
    {
        $container = $this->load(self::TRANSPORTS);
        $container->register('test.consumer', NotifierAdminRecipientsConsumer::class)->setAutowired(true);

        new AutowirePass()->process($container);

        [$notifier, $adminRecipients] = $container->getDefinition('test.consumer')->getArguments();
        $this->assertSame($container->getDefinition('notifier'), $container->findDefinition((string) $notifier));
        $this->assertSame($container->getDefinition('notifier'), $container->findDefinition((string) $adminRecipients));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheDataCollectorIsDroppedWithoutAProfiler(bool $debug)
    {
        $this->assertFalse($this->load(self::TRANSPORTS, ['mailer', 'messenger'], $debug)->hasDefinition('notifier.data_collector'));
        $this->assertTrue($this->load(self::TRANSPORTS, ['mailer', 'messenger', 'profiler'], $debug)->hasDefinition('notifier.data_collector'));
    }

    /**
     * @param list<string> $neighbours services another bundle would have registered
     */
    private function load(array $config = [], array $neighbours = [], bool $debug = false): ContainerBuilder
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.debug' => $debug, 'kernel.bundles' => []]));
        new NotifierBundle()->getContainerExtension()->load([$config], $container);

        if (\in_array('mailer', $neighbours, true)) {
            $container->register('mailer.envelope_listener')->setArguments(['sender@example.org']);
        }

        if (\in_array('messenger', $neighbours, true)) {
            $container->register('app.message_bus');
            $container->setAlias('messenger.default_bus', 'app.message_bus');
        }

        foreach (['profiler', 'test.client'] as $id) {
            if (\in_array(str_replace('.client', '', $id), $neighbours, true)) {
                $container->register($id);
            }
        }

        new ContainerRemoveMissingDependenciesPass()->process($container);
        new RemoveMissingDependenciesPass()->process($container);

        return $container;
    }
}

class NotifierWebhookConsumer
{
    public function __construct(
        #[Target('notifier.twilio')] public RequestParserInterface $parser,
    ) {
    }
}

class NotifierAdminRecipientsConsumer
{
    public function __construct(
        public NotifierInterface $notifier,
        public AdminRecipientsProviderInterface $adminRecipients,
    ) {
    }
}
