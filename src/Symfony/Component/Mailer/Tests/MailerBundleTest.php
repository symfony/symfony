<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests;

use Opis\JsonSchema\Validator as JsonSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass as ContainerRemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Bridge\Mailgun\Webhook\MailgunRequestParser;
use Symfony\Component\Mailer\Bridge\Sendora\Webhook\SendoraRequestParser;
use Symfony\Component\Mailer\Bridge\SendPulse\Transport\SendPulseTransportFactory;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\EventListener\InMemoryPgpPublicKeyRepository;
use Symfony\Component\Mailer\EventListener\InMemorySmimeCertificateRepository;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\MailerBundle;
use Symfony\Component\Mailer\Tests\Transport\Smtp\DummyStream;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Yaml\Schema\SchemaValidator;

class MailerBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/sf_mailer_bundle_test';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testTheMailerSendsThroughTheConfiguredTransport()
    {
        $kernel = new TestMailerKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $container->get('test.mailer')->send(new Email()->from('from@example.org')->to('to@example.org')->subject('Hello')->text('World'));

        $events = $container->get('test.message_logger')->getEvents()->getEvents();
        $sent = array_filter($events, static fn (MessageEvent $event) => !$event->isQueued());
        $this->assertCount(1, $sent);

        $envelope = current($sent)->getEnvelope();
        $this->assertSame('sender@example.org', $envelope->getSender()->getAddress());
        $this->assertSame(['redirected@example.org'], array_map(static fn (Address $address) => $address->getAddress(), $envelope->getRecipients()));
    }

    #[TestWith(['%env(default::csv:SYMFONY_TEST_MAILER_RECIPIENTS)%', null, ['to@example.org']])]
    #[TestWith(['%env(default::csv:SYMFONY_TEST_MAILER_RECIPIENTS)%', '', ['to@example.org']])]
    #[TestWith(['%env(default::csv:SYMFONY_TEST_MAILER_RECIPIENTS)%', 'one@example.org,,two@example.org', ['one@example.org', 'two@example.org']])]
    #[TestWith(['%env(default::SYMFONY_TEST_MAILER_RECIPIENTS)%', 'one@example.org', ['one@example.org']])]
    #[TestWith([['static@example.org', '%env(default::csv:SYMFONY_TEST_MAILER_RECIPIENTS)%'], null, ['static@example.org']])]
    #[TestWith([['static@example.org', '%env(default::csv:SYMFONY_TEST_MAILER_RECIPIENTS)%', 'last@example.org'], 'one@example.org,two@example.org', ['static@example.org', 'one@example.org', 'two@example.org', 'last@example.org']])]
    #[TestWith(['%env(default::csv:SYMFONY_TEST_MAILER_RECIPIENTS)%', 'one@example.org,not-an-address', null])]
    public function testEnvelopeRecipientsSupportEnvVarProcessors(string|array $recipients, ?string $value, ?array $expected)
    {
        $env = 'SYMFONY_TEST_MAILER_RECIPIENTS';
        $previous = $_ENV[$env] ?? null;
        $_ENV[$env] = 'compile-time@example.org';

        $kernel = new TestMailerKernel('test', true, $this->varDir, $recipients);

        try {
            $kernel->boot();

            if (null === $value) {
                unset($_ENV[$env]);
            } else {
                $_ENV[$env] = $value;
            }

            $container = $kernel->getContainer();
            if (null === $expected) {
                $this->expectException(RfcComplianceException::class);
            }

            $container->get('test.mailer')->send(new Email()->from('from@example.org')->to('to@example.org')->subject('Hello')->text('World'));

            $events = $container->get('test.message_logger')->getEvents()->getEvents();
            $sent = array_filter($events, static fn (MessageEvent $event) => !$event->isQueued());
            $this->assertCount(1, $sent);
            $this->assertSame($expected, array_map(static fn (Address $address) => $address->getAddress(), current($sent)->getEnvelope()->getRecipients()));
        } finally {
            $kernel->shutdown();
            if (null === $previous) {
                unset($_ENV[$env]);
            } else {
                $_ENV[$env] = $previous;
            }
        }
    }

    public function testTheSmtpTransportsAreStoppedWhenTheKernelShutsDown()
    {
        $kernel = new TestShutdownMailerKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();
        $stream = $container->get('test.dummy_smtp_transport_factory')->stream;
        // the transports outlive the kernel, as they would in a reference cycle
        $transports = $container->get('test.mailer.transports');

        $container->get('test.mailer')->send(new Email()->from('from@example.org')->to('to@example.org')->subject('Hello')->text('World'));
        $this->assertFalse($stream->isClosed());

        $container->get('services_resetter')->reset();
        $this->assertFalse($stream->isClosed());

        $kernel->shutdown();
        $this->assertTrue($stream->isClosed());
    }

    public function testSendPulseTransportFactoryIsRegistered()
    {
        $container = $this->load(['dsn' => 'sendpulse+api://api-key@default']);

        $this->assertTrue($container->hasDefinition('mailer.transport_factory.sendpulse'));
        $this->assertSame(SendPulseTransportFactory::class, $container->getDefinition('mailer.transport_factory.sendpulse')->getClass());
    }

    public function testTheTransportsAreRegisteredFromTheDsn()
    {
        $container = $this->load(['dsn' => 'smtp://example.com']);

        $this->assertTrue($container->hasAlias('mailer'));
        $this->assertTrue($container->hasAlias('mailer.default_transport'));
        $this->assertSame(['main' => 'smtp://example.com'], $container->getDefinition('mailer.transports')->getArgument(0));
        $this->assertSame([['method' => 'close', 'on_shutdown' => 'only']], $container->getDefinition('mailer.transports')->getTag('kernel.reset'));
    }

    public function testTheTransportsAreRegisteredFromTheTransportsOption()
    {
        $container = $this->load(['transports' => ['transport1' => 'smtp://example1.com', 'transport2' => 'smtp://example2.com']]);

        $this->assertSame([
            'transport1' => 'smtp://example1.com',
            'transport2' => 'smtp://example2.com',
        ], $container->getDefinition('mailer.transports')->getArgument(0));
    }

    public function testTheEnvelopeListenerIsWiredWithTheConfiguredAddresses()
    {
        $container = $this->load(['dsn' => 'smtp://example.com', 'envelope' => [
            'sender' => 'sender@example.org',
            'recipients' => ['redirected@example.org'],
            'allowed_recipients' => ['foobar@example\.org'],
        ]]);

        $listener = $container->getDefinition('mailer.envelope_listener');
        $this->assertSame('sender@example.org', $listener->getArgument(0));
        $this->assertSame(['redirected@example.org'], $listener->getArgument(1));
        $this->assertSame(['foobar@example\.org'], $listener->getArgument(2));
    }

    public function testTheDefaultMessageBusIsUsed()
    {
        $container = $this->load([]);

        $this->assertEquals(new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE), $container->getDefinition('mailer.mailer')->getArgument(1));
    }

    public function testTheConfiguredMessageBusIsUsed()
    {
        $container = $this->load(['message_bus' => 'app.another_bus']);

        $this->assertEquals(new Reference('app.another_bus'), $container->getDefinition('mailer.mailer')->getArgument(1));
    }

    public function testTheMessageBusCanBeDisabled()
    {
        $container = $this->load(['message_bus' => false]);

        $this->assertNull($container->getDefinition('mailer.mailer')->getArgument(1));
    }

    public function testTheRateLimiterOfATransportIsWired()
    {
        $container = $this->load(['transports' => ['main' => ['dsn' => 'smtp://example.com', 'rate_limiter' => 'foo_limiter']]]);

        $locator = $container->getDefinition('mailer.rate_limiter_locator');
        $this->assertEquals(new Reference('limiter.foo_limiter'), $locator->getArgument(0)['main']);
    }

    public function testTheRateLimiterLocatorIsDroppedWhenNoTransportIsLimited()
    {
        $container = $this->load(['dsn' => 'smtp://example.com']);

        $this->assertFalse($container->hasDefinition('mailer.rate_limiter_locator'));
    }

    public function testTheHeadersAreAddedToTheMessageListener()
    {
        $container = $this->load(['dsn' => 'smtp://example.com', 'headers' => [
            'from' => 'from@example.org',
            'X-Custom' => 'foo',
        ]]);

        $calls = $container->getDefinition('mailer.message_listener')->getArgument(0)->getMethodCalls();
        $this->assertSame([['addHeader', ['from', 'from@example.org']], ['addHeader', ['X-Custom', 'foo']]], $calls);
    }

    public function testAHeaderAcceptsAListOfAddresses()
    {
        $container = $this->load(['dsn' => 'smtp://example.com', 'headers' => [
            'bcc' => ['bcc1@example.org', 'bcc2@example.org'],
        ]]);

        $calls = $container->getDefinition('mailer.message_listener')->getArgument(0)->getMethodCalls();
        $this->assertSame([['addHeader', ['bcc', ['bcc1@example.org', 'bcc2@example.org']]]], $calls);
    }

    public function testTheHeadersAcceptEnvVars()
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.debug' => false,
            'env(MAILER_FROM)' => 'from@example.org',
            'env(MAILER_BCC)' => '["bcc1@example.org", "bcc2@example.org"]',
        ]));
        $container->registerExtension($extension = new MailerBundle()->getContainerExtension());
        $container->loadFromExtension($extension->getAlias(), ['dsn' => 'smtp://example.com', 'headers' => [
            'From' => '%env(MAILER_FROM)%',
            'Bcc' => '%env(json:MAILER_BCC)%',
        ]]);
        new MergeExtensionConfigurationPass()->process($container);

        $headers = new Headers();
        foreach ($container->getDefinition('mailer.message_listener')->getArgument(0)->getMethodCalls() as [$method, $arguments]) {
            $headers->$method(...$container->resolveEnvPlaceholders($arguments, true));
        }

        $this->assertSame('from@example.org', $headers->get('From')->getBodyAsString());
        $this->assertSame('bcc1@example.org, bcc2@example.org', $headers->get('Bcc')->getBodyAsString());
    }

    #[TestWith([null, 'null'])]
    #[TestWith([true, 'bool'])]
    public function testAHeaderWithoutAValueIsRejected(?bool $value, string $type)
    {
        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage(\sprintf('Invalid type for path "mailer.headers.X-Foo". Expected "array", but got "%s"', $type));

        $this->load(['dsn' => 'smtp://example.com', 'headers' => ['X-Foo' => $value]]);
    }

    #[RequiresMethod(JsonSchemaValidator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    #[DataProvider('provideHeadersConfigs')]
    public function testTheJsonSchemaDescribesTheShapesOfHeaders(mixed $headers, bool $valid)
    {
        $tree = new MailerBundle()->getContainerExtension()->getConfiguration([], new ContainerBuilder())->getConfigTreeBuilder()->buildTree();
        $schemaFile = tempnam(sys_get_temp_dir(), 'sf_mailer_schema_');

        try {
            file_put_contents($schemaFile, json_encode(new JsonSchemaDumper()->dump($tree)));
            $errors = new SchemaValidator()->validate(['headers' => $headers], $schemaFile);
        } finally {
            unlink($schemaFile);
        }

        $this->assertSame($valid, [] === $errors, json_encode($errors));
    }

    public static function provideHeadersConfigs(): iterable
    {
        yield 'string' => [['From' => 'from@example.org', 'X-Custom' => 'foo'], true];
        yield 'list of addresses' => [['Bcc' => ['bcc1@example.org', 'bcc2@example.org']], true];
        yield 'value key' => [['Bcc' => ['value' => ['bcc1@example.org']]], true];
        yield 'integer' => [['X-Priority' => 1], false];
        yield 'null' => [['X-Foo' => null], false];
        yield 'true' => [['X-Foo' => true], false];
        yield 'scalar' => ['from@example.org', false];
    }

    public function testTheMessageListenerIsDroppedWhenNoHeaderIsConfigured()
    {
        $container = $this->load(['dsn' => 'smtp://example.com']);

        $this->assertFalse($container->hasDefinition('mailer.message_listener'));
    }

    public function testTrackingAddsATrackingHeader()
    {
        $container = $this->load(['tracking' => ['opens' => false, 'clicks' => false]]);

        $calls = $container->getDefinition('mailer.message_listener')->getArgument(0)->getMethodCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('add', $calls[0][0]);
        $this->assertSame(TrackingHeader::class, $calls[0][1][0]->getClass());
        $this->assertSame([false, false], $calls[0][1][0]->getArguments());
    }

    public function testTrackingYieldsToAnExplicitTrackingHeader()
    {
        $container = $this->load([
            'tracking' => ['opens' => true],
            'headers' => ['X-Track' => 'opens=true; clicks=default'],
        ]);

        $calls = $container->getDefinition('mailer.message_listener')->getArgument(0)->getMethodCalls();
        $this->assertCount(1, $calls);
        $this->assertSame([['addHeader', ['X-Track', 'opens=true; clicks=default']]], $calls);
    }

    public function testTheSmimeEncrypterIsWiredWithAnInMemoryRepository()
    {
        $container = $this->load(['smime_encrypter' => [
            'certificates' => ['r1@example.com' => '/path/to/r1.crt'],
            'on_missing_certificate' => 'fail',
            'encrypt_for_sender' => true,
        ]]);

        $repository = $container->getDefinition('mailer.smime_encrypter.repository');
        $this->assertSame(InMemorySmimeCertificateRepository::class, $repository->getClass());
        $this->assertSame(['r1@example.com' => '/path/to/r1.crt'], $repository->getArgument(0));

        $listener = $container->getDefinition('mailer.smime_encrypter.listener');
        $this->assertSame('fail', $listener->getArgument(2));
        $this->assertTrue($listener->getArgument(3));
    }

    public function testTheSmimeEncrypterIsWiredWithTheConfiguredRepository()
    {
        $container = $this->load(['smime_encrypter' => ['repository' => 'my_repository']]);

        $this->assertSame('my_repository', (string) $container->getAlias('mailer.smime_encrypter.repository'));

        $listener = $container->getDefinition('mailer.smime_encrypter.listener');
        $this->assertSame('send_unencrypted', $listener->getArgument(2));
        $this->assertFalse($listener->getArgument(3));
    }

    public function testThePgpSignerAndEncrypterAreWired()
    {
        $container = $this->load([
            'pgp_signer' => [
                'secret_key' => '/path/to/secret.asc',
                'public_key' => '/path/to/public.asc',
                'passphrase' => 'passphrase',
                'digest_algorithm' => 'SHA256',
            ],
            'pgp_encrypter' => [
                'keys' => ['r1@example.com' => '/path/to/r1.asc'],
                'cipher_algorithm' => 'AES192',
                'hide_recipients' => true,
                'on_missing_key' => 'skip',
                'encrypt_for_sender' => true,
            ],
        ]);

        $signer = $container->getDefinition('mailer.pgp_signer');
        $this->assertSame('/path/to/secret.asc', $signer->getArgument(0));
        $this->assertSame('/path/to/public.asc', $signer->getArgument(1));
        $this->assertSame('passphrase', $signer->getArgument(2));
        $this->assertSame(['binary' => 'gpg', 'digest_algorithm' => 'SHA256'], $signer->getArgument(3));

        $repository = $container->getDefinition('mailer.pgp_encrypter.repository');
        $this->assertSame(InMemoryPgpPublicKeyRepository::class, $repository->getClass());
        $this->assertSame(['r1@example.com' => '/path/to/r1.asc'], $repository->getArgument(0));

        $this->assertSame([
            'binary' => 'gpg',
            'cipher_algorithm' => 'AES192',
            'timeout' => 60.0,
            'hide_recipients' => true,
        ], $container->getDefinition('mailer.pgp_encrypter')->getArgument(0));

        $listener = $container->getDefinition('mailer.pgp_encrypter.listener');
        $this->assertSame('skip', $listener->getArgument(2));
        $this->assertTrue($listener->getArgument(3));
    }

    public function testTheSignersAreDroppedWhenDisabled()
    {
        $container = $this->load([]);

        foreach (['dkim_signer', 'smime_signer', 'pgp_signer', 'pgp_encrypter'] as $signer) {
            $this->assertFalse($container->hasDefinition('mailer.'.$signer), $signer);
            $this->assertFalse($container->hasDefinition('mailer.'.$signer.'.listener'), $signer);
        }

        $this->assertFalse($container->hasDefinition('mailer.smime_encrypter.listener'));
    }

    public function testTheWebhookRequestParsersAreRegistered()
    {
        $container = $this->load([]);

        $this->assertTrue($container->hasDefinition('mailer.webhook.request_parser.mailgun'));
    }

    public function testTheWebhookRequestParsersAreAutowiredByTarget()
    {
        $container = $this->load([]);
        $container->register('test.consumer', MailerWebhookConsumer::class)->setAutowired(true);

        new AutowirePass()->process($container);

        $this->assertSame(MailgunRequestParser::class, $container->findDefinition((string) $container->getDefinition('test.consumer')->getArgument(0))->getClass());
        $this->assertTrue($container->getAlias(MailgunRequestParser::class)->isDeprecated());
    }

    public function testTheWebhookRequestParsersAddedSince82HaveNoAliasNamedAfterTheirClass()
    {
        $container = $this->load([]);

        $this->assertTrue($container->hasDefinition('mailer.webhook.request_parser.sendora'));
        $this->assertFalse($container->hasAlias(SendoraRequestParser::class));
    }

    public function testTheWebhookRequestParsersAreGivenTheClock()
    {
        $container = $this->load([]);
        $clock = new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE);

        foreach (['ahasend' => 1, 'groundmail' => 1, 'mailgun' => 1, 'mailomat' => 2, 'mailway' => 1, 'resend' => 1, 'scaleway' => '$clock', 'sendgrid' => 1, 'sendora' => 1, 'sweego' => 1, 'teneo' => 1] as $provider => $argument) {
            $this->assertEquals($clock, $container->getDefinition('mailer.webhook.request_parser.'.$provider)->getArgument($argument), $provider);
        }
    }

    public function testTheScalewayRequestParserCachesTheCertificatesInTheWebhookPool()
    {
        $container = $this->load([]);

        $this->assertEquals(new Reference('cache.mailer.webhook', ContainerInterface::NULL_ON_INVALID_REFERENCE), $container->getDefinition('mailer.webhook.request_parser.scaleway')->getArgument(2));

        $pool = $container->getDefinition('cache.mailer.webhook');
        $this->assertSame('cache.app', $pool->getParent());
        $this->assertSame([
            'cache.pool' => [[]],
            'kernel.test_state' => [['method' => 'clear']],
            'container.remove_if_missing' => [['service' => 'cache.app']],
        ], $pool->getTags());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheDataCollectorGoesWithTheProfiler(bool $debug)
    {
        $container = $this->load([], $debug);
        new ContainerRemoveMissingDependenciesPass()->process($container);
        $this->assertFalse($container->hasDefinition('mailer.data_collector'));

        $container = $this->load([], $debug);
        $container->register('profiler', \stdClass::class);
        new ContainerRemoveMissingDependenciesPass()->process($container);
        $this->assertTrue($container->hasDefinition('mailer.data_collector'));
    }

    public function testNothingIsRegisteredWhenDisabled()
    {
        $container = $this->load(['enabled' => false]);

        $this->assertFalse($container->hasDefinition('mailer.mailer'));
        $this->assertFalse($container->hasDefinition('mailer.transports'));
        $this->assertFalse($container->hasDefinition('console.command.mailer_test'));
    }

    private function load(array $config, bool $debug = false): ContainerBuilder
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.debug' => $debug]));
        new MailerBundle()->getContainerExtension()->load([$config], $container);

        return $container;
    }
}

class TestMailerKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir, private string|array $recipients = ['redirected@example.org'])
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new MailerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('mailer', [
            'dsn' => 'null://null',
            'envelope' => [
                'sender' => 'sender@example.org',
                'recipients' => $this->recipients,
            ],
        ]);

        $container->services()
            // the message logger is kept only when a profiler or the test client collects it
            ->set('test.client', \stdClass::class)
            ->alias('test.mailer', 'mailer')->public()
            ->alias('test.message_logger', 'mailer.message_logger_listener')->public()
        ;
    }
}

class TestShutdownMailerKernel extends AbstractKernel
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
        yield new MailerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('mailer', [
            'dsn' => 'failover(dummy-smtp://default null://null)',
        ]);

        $container->services()
            ->set('test.dummy_smtp_transport_factory', DummySmtpTransportFactory::class)
                ->tag('mailer.transport_factory')
                ->public()
            ->alias('test.mailer', 'mailer')->public()
            ->alias('test.mailer.transports', 'mailer.transports')->public()
        ;
    }
}

class DummySmtpTransportFactory implements TransportFactoryInterface
{
    public DummyStream $stream;

    public function __construct()
    {
        $this->stream = new DummyStream();
    }

    public function create(Dsn $dsn): TransportInterface
    {
        return new SmtpTransport($this->stream);
    }

    public function supports(Dsn $dsn): bool
    {
        return 'dummy-smtp' === $dsn->getScheme();
    }
}

class MailerWebhookConsumer
{
    public function __construct(
        #[Target('mailer.mailgun')] public RequestParserInterface $parser,
    ) {
    }
}
