<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\DependencyInjection;

use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\MappedSuperclass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\Compiler\DefaultMessageBusPass;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\Compiler\RemoveUnusedSessionMarshallingHandlerPass;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\Compiler\ReportMissingDependenciesPass;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Tests\TestCase;
use Symfony\Bundle\FullStack;
use Symfony\Component\Asset\AssetBundle;
use Symfony\Component\AssetMapper\AssetMapperBundle;
use Symfony\Component\AssetMapper\DependencyInjection\RemoveMissingDependenciesPass as AssetMapperRemoveMissingDependenciesPass;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\PdoTagAwareAdapter;
use Symfony\Component\Cache\Adapter\PhpArrayAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheBundle;
use Symfony\Component\Cache\DependencyInjection\CachePoolPass;
use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AddBehaviorDescribingTagsPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass as ContainerRemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\ClosureLoader;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\CacheWarmer\TypeInfoFormTypeGuesserCacheWarmer;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\TypeInfoFormTypeGuesser;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerBundle;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\Exception\ChunkCacheItemNotFoundException;
use Symfony\Component\HttpClient\HttpClientBundle;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\ThrottlingHttpClient;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\SigningSessionHandler;
use Symfony\Component\HttpKernel\Attribute\Lock;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\LockValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RateLimitValueResolver;
use Symfony\Component\HttpKernel\DependencyInjection\LoggerPass;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\EventListener\IdempotencyListener;
use Symfony\Component\HttpKernel\EventListener\LockAttributeListener;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\EventListener\RateLimitAttributeListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Fragment\FragmentUriGeneratorInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\JsonStreamer\JsonStreamerBundle;
use Symfony\Component\Lock\LockBundle;
use Symfony\Component\Mailer\DependencyInjection\RemoveMissingDependenciesPass as MailerRemoveMissingDependenciesPass;
use Symfony\Component\Mailer\MailerBundle;
use Symfony\Component\Messenger\DependencyInjection\RemoveMissingDependenciesPass;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\Notifier\DependencyInjection\RemoveMissingDependenciesPass as NotifierRemoveMissingDependenciesPass;
use Symfony\Component\Notifier\NotifierBundle;
use Symfony\Component\PropertyAccess\PropertyAccessBundle;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyInfo\PropertyInfoBundle;
use Symfony\Component\RateLimiter\DependencyInjection\DefaultLockFactoryPass;
use Symfony\Component\RateLimiter\RateLimiterBundle;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventHandler;
use Symfony\Component\RemoteEvent\RemoteEventBundle;
use Symfony\Component\Routing\RouterBundle;
use Symfony\Component\Scheduler\SchedulerBundle;
use Symfony\Component\Security\Core\AuthenticationEvents;
use Symfony\Component\Semaphore\SemaphoreBundle;
use Symfony\Component\Semaphore\Store\StoreFactory as SemaphoreStoreFactory;
use Symfony\Component\Serializer\Mapping\Loader\XmlFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\SerializerBundle;
use Symfony\Component\Translation\Command\XliffUpdateSourcesCommand;
use Symfony\Component\Translation\DependencyInjection\RemoveMissingDependenciesPass as TranslatorRemoveMissingDependenciesPass;
use Symfony\Component\Translation\DependencyInjection\TranslatorPass;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Translation\TranslationBundle;
use Symfony\Component\TypeInfo\TypeInfoBundle;
use Symfony\Component\Uid\Factory\UuidFactory;
use Symfony\Component\Uid\UidBundle;
use Symfony\Component\Uid\Uuid47Transformer;
use Symfony\Component\Validator\Constraints\Traverse;
use Symfony\Component\Validator\DependencyInjection\AddConstraintValidatorsPass;
use Symfony\Component\Validator\DependencyInjection\RemoveMissingDependenciesPass as ValidatorRemoveMissingDependenciesPass;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\ValidationBundle;
use Symfony\Component\Webhook\DependencyInjection\RemoveMissingDependenciesPass as WebhookRemoveMissingDependenciesPass;
use Symfony\Component\Webhook\WebhookBundle;
use Symfony\Component\WebLink\EventListener\AddLinkHeaderListener;
use Symfony\Component\WebLink\WebLinkBundle;
use Symfony\Component\Workflow\Workflow;
use Symfony\Component\Workflow\WorkflowBundle;
use Symfony\Component\Yaml\Schema\SchemaResolverInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

abstract class FrameworkExtensionTestCase extends TestCase
{
    private static array $containerCache = [];

    abstract protected function loadFromFile(ContainerBuilder $container, $file);

    public function testFormCsrfProtection()
    {
        $container = $this->createContainerFromFile('full');

        $def = $container->getDefinition('form.type_extension.csrf');

        $this->assertTrue($container->getParameter('form.type_extension.csrf.enabled'));
        $this->assertEquals('%form.type_extension.csrf.enabled%', $def->getArgument(1));
        $this->assertEquals('_csrf', $container->getParameter('form.type_extension.csrf.field_name'));
        $this->assertEquals('%form.type_extension.csrf.field_name%', $def->getArgument(2));
    }

    public function testFormCsrfProtectionWithCsrfDisabled()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('To use form CSRF protection, "framework.csrf_protection" must be enabled.');

        $this->createContainerFromFile('form_csrf_disabled');
    }

    public function testPropertyAccessConfigurationIsForwardedToPropertyAccessBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new PropertyAccessBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_property_access');
        $container->compile();

        $def = $container->getDefinition('test_property_accessor');
        $this->assertSame(PropertyAccessor::MAGIC_GET | PropertyAccessor::MAGIC_CALL, $def->getArgument(0));
        $this->assertSame(PropertyAccessor::THROW_ON_INVALID_INDEX, $def->getArgument(1));
        $this->assertTrue($def->getArgument(5));
    }

    public function testRequestAndSessionValueResolversRunBeforeEntityValueResolver()
    {
        $container = $this->createContainerFromFile('full');

        // DoctrineBundle ships EntityValueResolver at priority 110. Lower priorities trigger an
        // entity-manager bootstrap on every Request/Session controller argument before the
        // dedicated resolver is asked, costing tens of ms per request.
        $entityValueResolverPriority = 110;

        $requestTag = $container->getDefinition('argument_resolver.request')->getTag('controller.argument_value_resolver');
        $this->assertGreaterThan($entityValueResolverPriority, $requestTag[0]['priority']);

        $sessionTag = $container->getDefinition('argument_resolver.session')->getTag('controller.argument_value_resolver');
        $this->assertGreaterThan($entityValueResolverPriority, $sessionTag[0]['priority']);
    }

    public function testCacheAttributeListenerUsesACachedExpressionLanguage()
    {
        $container = $this->createContainerFromFile('default_config');

        $this->assertEquals(new Reference('controller.expression_language', ContainerInterface::NULL_ON_INVALID_REFERENCE), $container->getDefinition('controller.cache_attribute_listener')->getArgument(0));
        $this->assertEquals(new Reference('cache.controller_expression_language', ContainerInterface::NULL_ON_INVALID_REFERENCE), $container->getDefinition('controller.expression_language')->getArgument(0));
        $this->assertTrue($container->getDefinition('controller.expression_language')->isLazy());
    }

    public function testIsSignatureValidAttributeListenerUsesTheExpressionLanguageOfControllers()
    {
        $container = $this->createContainerFromFile('default_config');

        $this->assertEquals(new Reference('controller.expression_language', ContainerInterface::NULL_ON_INVALID_REFERENCE), $container->getDefinition('controller.is_signature_valid_attribute_listener')->getArgument(1));
    }

    public function testControllerExpressionLanguageListsTheVariablesOfControllerEvents()
    {
        $container = $this->createContainerFromFile('default_config');
        $tags = $container->getDefinition('controller.expression_language')->getTag('expression_language.compiled');

        $expressionLanguage = new class extends ExpressionLanguage {
            public array $variables = [];

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                $this->variables = array_keys($values);

                return null;
            }
        };
        (new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static fn () => null, [], new Request(), HttpKernelInterface::MAIN_REQUEST))->evaluate(new Expression('true'), $expressionLanguage);

        $this->assertSame($expressionLanguage->variables, $tags[0]['variables']);
        $this->assertArrayNotHasKey('variables', $tags[1]);
    }

    public function testControllerExpressionLanguageListsEveryExpressionPropertyOfHttpKernelAttributes()
    {
        $container = $this->createContainerFromFile('default_config');

        $listed = [];
        foreach ($container->getDefinition('controller.expression_language')->getTag('expression_language.compiled') as $tag) {
            foreach ([$tag['attributes'] ?? [], $tag['string_expressions'] ?? []] as $attributes) {
                foreach ($attributes as $class => $properties) {
                    foreach ($properties as $property) {
                        $listed[] = $class.'::$'.$property;
                    }
                }
            }
        }

        $expressionProperties = [];
        $localAttributes = __DIR__.'/../../../../Component/HttpKernel/Attribute';
        $r = new \ReflectionClass(Lock::class);
        foreach (glob(\dirname($r->getFileName()).'/*.php') as $file) {
            // A newer HttpKernel can provide attributes and properties unknown to this version of FrameworkBundle.
            $localFile = is_dir($localAttributes) ? $localAttributes.'/'.basename($file) : $file;
            if (!is_file($localFile)) {
                continue;
            }

            $localCode = file_get_contents($localFile);
            $class = $r->getNamespaceName().'\\'.basename($file, '.php');

            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if (preg_match('/\$'.$property->name.'\b/', $localCode) && \in_array(Expression::class, preg_split('/[?|]/', (string) $property->getType()), true)) {
                    $expressionProperties[] = $class.'::$'.$property->name;
                }
            }
        }

        $this->assertNotSame([], $expressionProperties);
        $this->assertSame([], array_values(array_diff($expressionProperties, $listed)));
    }

    public function testCsrfProtectionNeedsSessionToBeEnabled()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('CSRF protection needs sessions to be enabled.');
        $this->createContainerFromFile('csrf_needs_session');
    }

    public function testCsrfProtectionForFormsEnablesCsrfProtectionAutomatically()
    {
        $container = $this->createContainerFromFile('csrf');

        $this->assertTrue($container->hasDefinition('security.csrf.token_manager'));
    }

    public function testFormsCsrfIsEnabledByDefault()
    {
        if (class_exists(FullStack::class)) {
            $this->markTestSkipped('testing with the FullStack prevents verifying default values');
        }
        $container = $this->createContainerFromFile('form_default_csrf');

        $this->assertTrue($container->hasDefinition('security.csrf.token_manager'));
        $this->assertTrue($container->hasParameter('form.type_extension.csrf.enabled'));
        $this->assertTrue($container->getParameter('form.type_extension.csrf.enabled'));
    }

    public function testHttpMethodOverride()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertFalse($container->getParameter('kernel.http_method_override'));
    }

    public function testAllowedHttpMethodOverride()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertNull($container->getParameter('kernel.allowed_http_method_override'));
    }

    public function testAllowedHttpMethodOverrideWithSpecificMethods()
    {
        $container = $this->createContainerFromClosure(static function ($container) {
            $container->loadFromExtension('framework', [
                'http_method_override' => true,
                'allowed_http_method_override' => ['PUT', 'DELETE'],
                'secret' => 's3cr3t',
            ]);
        });

        $this->assertTrue($container->getParameter('kernel.http_method_override'));
        $this->assertEquals(['PUT', 'DELETE'], $container->getParameter('kernel.allowed_http_method_override'));
    }

    public function testTrustXSendfileTypeHeader()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertTrue($container->getParameter('kernel.trust_x_sendfile_type_header'));
    }

    public function testEsi()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertTrue($container->hasDefinition('esi'), '->registerEsiConfiguration() loads esi.xml');
        $this->assertTrue($container->hasDefinition('fragment.renderer.esi'), 'The ESI fragment renderer is registered');
    }

    public function testEsiDisabled()
    {
        $container = $this->createContainerFromFile('esi_disabled');

        $this->assertFalse($container->hasDefinition('fragment.renderer.esi'), 'The ESI fragment renderer is not registered');
        $this->assertFalse($container->hasDefinition('esi'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testFragmentsAndHinclude()
    {
        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.2: Setting the "framework.fragments.hinclude_default_template" configuration option is deprecated. It will be removed in version 9.0.');

        $container = $this->createContainerFromFile('fragments_and_hinclude');
        $this->assertTrue($container->has('fragment.uri_generator'));
        $this->assertTrue($container->hasAlias(FragmentUriGeneratorInterface::class));
        $this->assertTrue($container->hasParameter('fragment.renderer.hinclude.global_template'));
        $this->assertSame('global_hinclude_template', $container->getDefinition('fragment.renderer.hinclude')->getArgument(2));
    }

    public function testFragmentsWithoutHincludeDefaultTemplate()
    {
        $container = $this->createContainerFromFile('fragments_without_hinclude_template');

        $this->assertTrue($container->hasDefinition('fragment.renderer.hinclude'));
        $this->assertTrue($container->hasParameter('fragment.renderer.hinclude.global_template'));
        $this->assertNull($container->getDefinition('fragment.renderer.hinclude')->getArgument(2));
    }

    public function testUriSignerSecretDefaultsToTheKernelSecret()
    {
        $container = $this->createContainerFromClosure(static function ($container) {
            $container->loadFromExtension('framework', [
                'secret' => 's3cr3t',
            ]);
        });

        $this->assertEquals(new Parameter('kernel.secret'), $container->getDefinition('uri_signer')->getArgument(0));
    }

    public function testUriSignerSecrets()
    {
        $container = $this->createContainerFromClosure(static function ($container) {
            $container->loadFromExtension('framework', [
                'secret' => 's3cr3t',
                'uri_signer' => ['secret' => ['n3w', 's3cr3t']],
            ]);
        });

        $this->assertSame(['n3w', 's3cr3t'], $container->getDefinition('uri_signer')->getArgument(0));
    }

    #[TestWith(['true', true])]
    #[TestWith(['false', false])]
    public function testTheEnvVarOfTheTestOptionIsResolvedWhenTheContainerIsCompiled(string $env, bool $enabled)
    {
        $_ENV['FRAMEWORK_TEST'] = $env;

        try {
            $container = $this->createContainerFromClosure(static function ($container) {
                $container->loadFromExtension('framework', [
                    'secret' => 's3cr3t',
                    'session' => true,
                    'test' => '%env(bool:FRAMEWORK_TEST)%',
                ]);
            });
        } finally {
            unset($_ENV['FRAMEWORK_TEST']);
        }

        $this->assertSame($enabled, $container->hasDefinition('test.service_container'));
        $this->assertSame($enabled ? 'session.storage.factory.mock_file' : 'session.storage.factory.native', (string) $container->getAlias('session.storage.factory'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testHincludeGlobalTemplateParameterIsDeprecated()
    {
        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.2: The "fragment.renderer.hinclude.global_template" parameter is deprecated. It will be removed in version 9.0.');

        $container = $this->createContainerFromFile('fragments_without_hinclude_template');

        $container->getParameter('fragment.renderer.hinclude.global_template');
    }

    public function testSsi()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertTrue($container->hasDefinition('ssi'), '->registerSsiConfiguration() loads ssi.xml');
        $this->assertTrue($container->hasDefinition('fragment.renderer.ssi'), 'The SSI fragment renderer is registered');
    }

    public function testSsiDisabled()
    {
        $container = $this->createContainerFromFile('ssi_disabled');

        $this->assertFalse($container->hasDefinition('fragment.renderer.ssi'), 'The SSI fragment renderer is not registered');
        $this->assertFalse($container->hasDefinition('ssi'));
    }

    public function testEsiAndSsiWithoutFragments()
    {
        $container = $this->createContainerFromFile('esi_and_ssi_without_fragments');

        $this->assertFalse($container->hasDefinition('fragment.renderer.hinclude'), 'The HInclude fragment renderer is not registered');
        $this->assertTrue($container->hasDefinition('fragment.renderer.esi'), 'The ESI fragment renderer is registered');
        $this->assertTrue($container->hasDefinition('fragment.renderer.ssi'), 'The SSI fragment renderer is registered');
    }

    public function testEnabledProfiler()
    {
        $container = $this->createContainerFromFile('profiler');

        $this->assertTrue($container->hasDefinition('profiler'), '->registerProfilerConfiguration() loads profiling.xml');
        $this->assertTrue($container->hasDefinition('data_collector.config'), '->registerProfilerConfiguration() loads collectors.xml');
        $this->assertTrue($container->hasDefinition('.data_collector.command'));
    }

    public function testDisabledProfiler()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertFalse($container->hasDefinition('profiler'), '->registerProfilerConfiguration() does not load profiling.xml');
        $this->assertFalse($container->hasDefinition('data_collector.config'), '->registerProfilerConfiguration() does not load collectors.xml');
    }

    public function testProfilerWithoutConsole()
    {
        $extension = new class extends FrameworkExtension {
            protected function hasConsole(): bool
            {
                return false;
            }

            public function getAlias(): string
            {
                return 'framework';
            }
        };

        $container = $this->createContainerFromFile('profiler', [], true, false, $extension);
        $container->compile();

        $this->assertFalse($container->hasDefinition('.data_collector.command'));
    }

    public function testProfilerExclusions()
    {
        if (8 > (new \ReflectionMethod(ProfilerListener::class, '__construct'))->getNumberOfParameters()) {
            $this->markTestSkipped('This test requires symfony/http-kernel 8.2 or higher.');
        }

        $container = $this->createContainerFromFile('profiler_exclusions');

        $definition = $container->getDefinition('profiler_listener');

        $this->assertSame(['^/\.well-known/'], $definition->getArgument(6));
        $this->assertSame([404 => [], 400 => ['^/foo', '^/bar']], $definition->getArgument(7));
    }

    public function testWorkflowsConfigurationIsForwardedToWorkflowBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new WorkflowBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_workflows');
        $container->compile();

        $this->assertSame(Workflow::class, $container->getDefinition('test_workflow')->getClass());
        $this->assertSame('article', $container->getDefinition('test_workflow')->getTag('workflow')[0]['name']);
    }

    public function testWebLinkConfigurationIsForwardedToWebLinkBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new WebLinkBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_web_link');
        $container->compile();

        $this->assertSame(AddLinkHeaderListener::class, $container->getDefinition('test_add_link_header_listener')->getClass());
    }

    #[DataProvider('provideRemoteEventConfigurationFixtures')]
    public function testRemoteEventConfigurationIsForwardedToRemoteEventBundle(string $file)
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new RemoteEventBundle()->getContainerExtension());
        $this->loadFromFile($container, $file);
        $container->compile();

        $this->assertSame(ConsumeRemoteEventHandler::class, $container->getDefinition('test_remote_event_handler')->getClass());
    }

    public static function provideRemoteEventConfigurationFixtures(): iterable
    {
        yield 'underscored' => ['legacy_remote_event'];
        yield 'hyphenated' => ['legacy_hyphenated_remote_event'];
    }

    public function testNotifierConfigurationIsForwardedToNotifierBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new NotifierBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_notifier');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $this->assertSame(['twilio' => 'null'], $container->getDefinition('texter.transports')->getArgument(0));
    }

    public function testRouterConfigurationIsForwardedToRouterBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new RouterBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_router');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $this->assertSame($container->getParameter('kernel.project_dir').'/config/routing.xml', $container->getParameter('router.resource'));
    }

    public function testRegisterSerializerExtractor()
    {
        $container = $this->createContainerFromFile('legacy_serializer', [], true, true, null, [new SerializerBundle()->getContainerExtension()]);

        $serializerExtractorDefinition = $container->getDefinition('property_info.serializer_extractor');

        $this->assertEquals('serializer.mapping.class_metadata_factory', $serializerExtractorDefinition->getArgument(0)->__toString());
        $this->assertTrue($serializerExtractorDefinition->isPrivate());
        $tag = $serializerExtractorDefinition->getTag('property_info.list_extractor');
        $this->assertEquals(['priority' => -999], $tag[0]);
    }

    public function testSerializerMapping()
    {
        $container = $this->createContainerFromFile('serializer_mapping_without_attributes', ['kernel.bundles_metadata' => ['TestBundle' => ['namespace' => 'Symfony\\Bundle\\FrameworkBundle\\Tests', 'path' => __DIR__.'/Fixtures/TestBundle']]], true, true, null, [new SerializerBundle()->getContainerExtension()]);
        $projectDir = $container->getParameter('kernel.project_dir');
        $configDir = __DIR__.'/Fixtures/TestBundle/Resources/config';
        $expectedLoaders = [
            new Reference('serializer.mapping.attribute_loader'),
            new Definition(XmlFileLoader::class, [$configDir.'/serialization.xml']),
            new Definition(YamlFileLoader::class, [$configDir.'/serialization.yml']),
            new Definition(YamlFileLoader::class, [$projectDir.'/config/serializer/foo.yml']),
            new Definition(XmlFileLoader::class, [$configDir.'/serializer_mapping/files/foo.xml']),
            new Definition(YamlFileLoader::class, [$configDir.'/serializer_mapping/files/foo.yml']),
            new Definition(YamlFileLoader::class, [$configDir.'/serializer_mapping/serialization.yml']),
            new Definition(YamlFileLoader::class, [$configDir.'/serializer_mapping/serialization.yaml']),
        ];

        foreach ($expectedLoaders as $loader) {
            if ($loader instanceof Definition && is_file($arg = $loader->getArgument(0))) {
                $loader->replaceArgument(0, strtr($arg, '/', \DIRECTORY_SEPARATOR));
            }
        }

        $loaders = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
        foreach ($loaders as $loader) {
            if ($loader instanceof Definition && is_file($arg = $loader->getArgument(0))) {
                $loader->replaceArgument(0, strtr($arg, '/', \DIRECTORY_SEPARATOR));
            }
        }
        $this->assertEquals($expectedLoaders, $loaders);
    }

    public function testAssetsConfigurationIsForwardedToAssetBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new AssetBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_assets');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $version = $container->getDefinition((string) $container->getDefinition('assets._default_package')->getArgument(1));
        $this->assertSame('v1', $version->getArgument(0));
    }

    public function testMailerConfigurationIsForwardedToMailerBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $this->loadFromFile($container, 'legacy_mailer');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $this->assertSame(['main' => 'smtp://example.com'], $container->getDefinition('mailer.transports')->getArgument(0));
    }

    public function testWebhookConfigurationIsForwardedToWebhookBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $this->loadFromFile($container, 'legacy_webhook');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $this->assertSame('sha512', $container->getDefinition('webhook.signer')->getArgument(0));
    }

    public function testSemaphoreConfigurationIsForwardedToSemaphoreBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new SemaphoreBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_semaphore');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $this->assertTrue($container->hasDefinition('semaphore.default.factory'));
        $storeDef = $container->getDefinition($container->getDefinition('semaphore.default.factory')->getArgument(0));
        $this->assertSame([SemaphoreStoreFactory::class, 'createStore'], $storeDef->getFactory());
        $this->assertSame('redis://localhost', $storeDef->getArgument(0));
    }

    public function testMessengerConfigurationIsForwardedToMessengerBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $this->loadFromFile($container, 'legacy_messenger');
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([]);
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $this->assertTrue($container->hasDefinition('messenger.transport.async'));
        $this->assertSame('in-memory://', $container->getDefinition('messenger.transport.async')->getArgument(0));
        $this->assertSame('messenger.bus.default', (string) $container->getAlias('messenger.default_bus'));
    }

    public function testHtmlSanitizerConfigurationIsForwardedToHtmlSanitizerBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new HtmlSanitizerBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_html_sanitizer');
        $container->compile();

        $this->assertSame(HtmlSanitizer::class, $container->getDefinition('test_html_sanitizer')->getClass());
        $this->assertSame('custom', $container->getDefinition('test_html_sanitizer')->getTag('html_sanitizer')[0]['sanitizer']);
    }

    public function testTypeInfoConfigurationIsForwardedToTypeInfoBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new TypeInfoBundle()->getContainerExtension());
        $this->loadFromFile($container, 'legacy_type_info');
        $container->compile();

        $this->assertSame(['CustomAlias' => 'int'], $container->getDefinition('test_type_info_context_factory')->getArgument(1));
    }

    public function testUidConfigurationIsForwardedToUidBundle()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret', 'kernel.runtime_environment' => 'test']);
        $container->registerExtension(new FrameworkExtension());
        $bundle = new UidBundle();
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        $this->loadFromFile($container, 'legacy_uid');
        $container->compile();

        $definition = $container->getDefinition('test_uuid_factory');
        $this->assertSame(UuidFactory::class, $definition->getClass());
        $this->assertSame(6, $definition->getArgument(0));
        $this->assertSame('73902feb-9b95-4fe5-9c6f-b3e6d29e77b5', $definition->getArgument(5));

        $this->assertSame(Uuid47Transformer::class, $container->getDefinition('test_uuid47_transformer')->getClass());
    }

    public function testLockConfigurationIsForwardedToLockBundle()
    {
        $container = $this->createContainerFromFile('legacy_lock');

        $this->assertTrue($container->hasDefinition('lock.default.factory'));
        $this->assertSame('.lock.flock.store', (string) $container->getDefinition('lock.default.factory')->getArgument(0));
        $this->assertSame('lock.default.factory', (string) $container->getAlias('lock.factory'));
    }

    public function testIdempotencyListener()
    {
        $container = $this->createContainerFromFile('legacy_lock');
        if (!class_exists(IdempotencyListener::class)) {
            $this->assertFalse($container->hasDefinition('idempotency.listener'));

            return;
        }

        $definition = $container->getDefinition('idempotency.listener');
        $locator = $definition->getArgument(0);
        $this->assertInstanceOf(ServiceLocatorArgument::class, $locator);
        $this->assertSame('lock.factory', $locator->getTaggedIteratorArgument()->getTag());
        $this->assertSame('name', $locator->getTaggedIteratorArgument()->getIndexAttribute());
        $this->assertSame('cache.idempotency', (string) $definition->getArgument(1));
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));
    }

    public function testLockAttributeListener()
    {
        $container = $this->createContainerFromFile('legacy_lock');

        $this->assertTrue($container->hasDefinition('lock.attribute_listener'));
        $definition = $container->getDefinition('lock.attribute_listener');
        $this->assertSame(LockAttributeListener::class, $definition->getClass());
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));
        $this->assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));

        $locator = $definition->getArgument(0);
        $this->assertInstanceOf(ServiceLocatorArgument::class, $locator);
        $this->assertSame('lock.factory', $locator->getTaggedIteratorArgument()->getTag());
        $this->assertSame('name', $locator->getTaggedIteratorArgument()->getIndexAttribute());
        $this->assertEquals(new Reference('request_stack'), $definition->getArgument(1));
        $this->assertEquals(new Reference('controller.expression_language', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(2));
        $this->assertSame(['key'], $container->getDefinition('controller.expression_language')->getTag('expression_language.compiled')[0]['attributes'][Lock::class]);
        $this->assertSame([['name' => 'default']], $container->getDefinition('lock.default.factory')->getTag('lock.factory'));
    }

    public function testLockAttributeListenerIsRemovedWhenLockIsDisabled()
    {
        $container = $this->createContainerFromFile('legacy_lock_disabled');

        $this->assertFalse($container->hasDefinition('lock.attribute_listener'));
        $this->assertFalse($container->hasDefinition('argument_resolver.lock'));
    }

    public function testLockValueResolver()
    {
        $container = $this->createContainerFromFile('legacy_lock');

        $definition = $container->getDefinition('argument_resolver.lock');
        $this->assertSame(LockValueResolver::class, $definition->getClass());
        $this->assertEquals([new Reference('lock.attribute_listener')], $definition->getArguments());
        $this->assertSame([['priority' => 100, 'name' => LockValueResolver::class]], $definition->getTag('controller.argument_value_resolver'));
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));
    }

    public function testEnabledPhpErrorsConfig()
    {
        $container = $this->createContainerFromFile('php_errors_enabled');

        $definition = $container->getDefinition('debug.error_handler_configurator');
        $this->assertEquals(new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertSame(-1, $container->getParameter('debug.error_handler.throw_at'));
    }

    public function testDisabledPhpErrorsConfig()
    {
        $container = $this->createContainerFromFile('php_errors_disabled');

        $definition = $container->getDefinition('debug.error_handler_configurator');
        $this->assertNull($definition->getArgument(0));
        $this->assertNull($definition->getArgument(1));
        $this->assertSame(0, $container->getParameter('debug.error_handler.throw_at'));
    }

    public function testPhpErrorsThrowFollowsDebugByDefault()
    {
        foreach ([true, false] as $debug) {
            $container = $this->createContainer(['kernel.debug' => $debug]);
            (new FrameworkExtension())->load([], $container);

            $this->assertSame($debug ? -1 : 0, $container->getParameter('debug.error_handler.throw_at'));
        }
    }

    public function testNullPhpErrorsSettingsFollowDebug()
    {
        foreach ([true, false] as $debug) {
            $container = $this->createContainer(['kernel.debug' => $debug]);
            (new FrameworkExtension())->load([['php_errors' => ['log' => null, 'throw' => null]]], $container);

            $this->assertEquals($debug ? new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE) : null, $container->getDefinition('debug.error_handler_configurator')->getArgument(0));
            $this->assertSame($debug ? -1 : 0, $container->getParameter('debug.error_handler.throw_at'));
        }
    }

    public function testIdeFollowsDebugByDefault()
    {
        foreach ([true, false] as $debug) {
            $container = $this->createContainer(['kernel.debug' => $debug]);
            (new FrameworkExtension())->load([], $container);

            $this->assertSame($debug ? '%env(default::SYMFONY_IDE)%' : null, $container->getParameter('debug.file_link_format'));
        }
    }

    public function testPhpErrorsWithLogLevel()
    {
        $container = $this->createContainerFromFile('php_errors_log_level');

        $definition = $container->getDefinition('debug.error_handler_configurator');
        $this->assertEquals(new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(0));
        $this->assertSame(8, $definition->getArgument(1));
    }

    public function testPhpErrorsWithLogLevels()
    {
        $container = $this->createContainerFromFile('php_errors_log_levels');

        $definition = $container->getDefinition('debug.error_handler_configurator');
        $this->assertEquals(new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(0));
        $this->assertSame([
            \E_NOTICE => LogLevel::ERROR,
            \E_WARNING => LogLevel::ERROR,
        ], $definition->getArgument(1));
    }

    public function testDebugHandlersListenerResolvesTheRuntimeModeFromEnvOnDemand()
    {
        $container = $this->createContainer(['kernel.runtime_mode.web' => '%env(bool:default::key:web:default:kernel.runtime_mode:)%']);
        (new FrameworkExtension())->load([], $container);

        $webMode = $container->getDefinition('debug.debug_handlers_listener')->getArgument(1);
        $this->assertInstanceOf(EnvClosureArgument::class, $webMode);
        $this->assertSame('%env(bool:default::key:web:default:kernel.runtime_mode:)%', $container->resolveEnvPlaceholders($webMode->getValue()));
    }

    public function testDebugHandlersListenerGetsAStaticRuntimeModeAsParameter()
    {
        $container = $this->createContainer(['kernel.runtime_mode.web' => true]);
        (new FrameworkExtension())->load([], $container);

        $this->assertSame('%kernel.runtime_mode.web%', $container->getDefinition('debug.debug_handlers_listener')->getArgument(1));
    }

    public function testDebugHandlersListenerIsReset()
    {
        $container = $this->createContainer();
        (new FrameworkExtension())->load([], $container);

        $this->assertSame([['method' => 'reset']], $container->getDefinition('debug.debug_handlers_listener')->getTag('kernel.reset'));
    }

    public function testExceptionsConfig()
    {
        $container = $this->createContainerFromFile('exceptions');

        $configuration = $container->getDefinition('exception_listener')->getArgument(3);

        $this->assertSame([
            BadRequestHttpException::class,
            NotFoundHttpException::class,
            ConflictHttpException::class,
            ServiceUnavailableHttpException::class,
        ], array_keys($configuration));

        $this->assertEqualsCanonicalizing([
            'log_channel' => null,
            'log_level' => 'info',
            'status_code' => 422,
        ], $configuration[BadRequestHttpException::class]);

        $this->assertEqualsCanonicalizing([
            'log_channel' => null,
            'log_level' => 'info',
            'status_code' => null,
        ], $configuration[NotFoundHttpException::class]);

        $this->assertEqualsCanonicalizing([
            'log_channel' => null,
            'log_level' => 'info',
            'status_code' => null,
        ], $configuration[ConflictHttpException::class]);

        $this->assertEqualsCanonicalizing([
            'log_channel' => null,
            'log_level' => null,
            'status_code' => 500,
        ], $configuration[ServiceUnavailableHttpException::class]);
    }

    public function testSession()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertEquals('fr', $container->getParameter('kernel.default_locale'));
        $this->assertSame('session.storage.factory.native', (string) $container->getAlias('session.storage.factory'));
        $this->assertSame('session.handler.native_file', (string) $container->getAlias('session.handler'));

        $options = $container->getParameter('session.storage.options');
        $this->assertEquals('_SYMFONY', $options['name']);
        $this->assertEquals(86400, $options['cookie_lifetime']);
        $this->assertEquals('/', $options['cookie_path']);
        $this->assertEquals('example.com', $options['cookie_domain']);
        $this->assertTrue($options['cookie_secure']);
        $this->assertFalse($options['cookie_httponly']);
        $this->assertTrue($options['use_cookies']);
        $this->assertEquals(108, $options['gc_divisor']);
        $this->assertEquals(1, $options['gc_probability']);
        $this->assertEquals(90000, $options['gc_maxlifetime']);

        $this->assertEquals('/path/to/sessions', $container->getParameter('session.save_path'));
    }

    public function testSessionDefaultSavePathUsesShareDir()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'session' => ['handler_id' => 'session.handler.native_file'],
            ]);
        }, ['kernel.cache_dir' => '/cache', 'kernel.share_dir' => '/share']);

        $this->assertSame('/share/sessions', $container->getParameter('session.save_path'));
    }

    public function testNullSessionHandler()
    {
        $container = $this->createContainerFromFile('session');

        $this->assertNull($container->getParameter('session.save_path'));
        $this->assertSame('session.handler.native', (string) $container->getAlias('session.handler'));

        $expected = ['session_factory', 'logger', 'session_collector', 'request_stack'];
        $this->assertEquals($expected, array_keys($container->getDefinition('session_listener')->getArgument(0)->getValues()));
        $this->assertFalse($container->getDefinition('session.storage.factory.native')->getArgument(3));
    }

    public function testSessionIsNotSignedByDefault()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', ['session' => true]);
        });

        $this->assertFalse($container->hasDefinition('session.signing_handler'));
        $this->assertFalse($container->hasDefinition('.session.signing_keys'));
    }

    public function testSessionSigningSecret()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'session' => ['handler_id' => null, 'signing_secret' => ['new', 'old']],
            ]);
        });

        $definition = $container->getDefinition('session.signing_handler');
        $this->assertSame(SigningSessionHandler::class, $definition->getClass());
        $this->assertSame(['session.handler', null, -1], $definition->getDecoratedService());
        $this->assertEquals([new Reference('session.signing_handler.inner'), new ServiceClosureArgument(new Reference('.session.signing_keys'))], $definition->getArguments());

        $keys = $container->getDefinition('.session.signing_keys');
        $this->assertSame([FrameworkBundle::class, 'deriveSessionSigningKeys'], $keys->getFactory());
        $this->assertSame(['new', 'old'], $keys->getArguments());
    }

    public function testSessionSigningSecretResolvesEnvVarsAtRuntime()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'session' => ['signing_secret' => '%env(SESSION_SIGNING_SECRET)%'],
            ]);
        }, ['env(SESSION_SIGNING_SECRET)' => 's3cr3t']);

        $arguments = $container->getDefinition('.session.signing_keys')->getArguments();
        $this->assertNotSame(['s3cr3t'], $arguments);
        $this->assertSame(['s3cr3t'], $container->resolveEnvPlaceholders($arguments, true));
    }

    public function testSessionSigningHandlerDecoratesTheMarshallingHandler()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'session' => ['handler_id' => null, 'signing_secret' => 's3cr3t'],
            ]);
            $container->register('session.encrypting_marshaller', \stdClass::class)
                ->setDecoratedService('session.marshaller');
        }, [], false);
        $container->addCompilerPass(new RemoveUnusedSessionMarshallingHandlerPass());
        $container->addCompilerPass(new DecoratorServicePass(), PassConfig::TYPE_OPTIMIZE);
        $container->compile();

        $this->assertSame('session.signing_handler', (string) $container->getAlias('session.handler'));
        $this->assertSame('session.marshalling_handler', (string) $container->getAlias('session.signing_handler.inner'));
        $this->assertSame('session.handler.native', (string) $container->getAlias('session.marshalling_handler.inner'));
    }

    public function testSessionSigningKeysAreDerivedFromTheSecrets()
    {
        $this->assertSame([
            hash_hkdf('sha256', 'new', 32, 'symfony.session'),
            hash_hkdf('sha256', 'old', 32, 'symfony.session'),
        ], FrameworkBundle::deriveSessionSigningKeys('new', 'old'));
        $this->assertSame([hash_hkdf('sha256', 'new', 32, 'symfony.session'), null], FrameworkBundle::deriveSessionSigningKeys('new', null));
    }

    public function testSessionSigningSecretCannotResolveToAnEmptyString()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "framework.session.signing_secret" option must not resolve to an empty string.');

        FrameworkBundle::deriveSessionSigningKeys('new', '');
    }

    public function testSessionStorageFactoryFollowsTestByDefault()
    {
        foreach ([true, false] as $test) {
            $container = $this->createContainer();
            (new FrameworkExtension())->load([['test' => $test, 'session' => true]], $container);

            $this->assertSame($test ? 'session.storage.factory.mock_file' : 'session.storage.factory.native', (string) $container->getAlias('session.storage.factory'));
        }

        $container = $this->createContainer();
        (new FrameworkExtension())->load([['test' => true, 'session' => ['storage_factory_id' => 'session.storage.factory.native']]], $container);

        $this->assertSame('session.storage.factory.native', (string) $container->getAlias('session.storage.factory'));
    }

    public function testRequest()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertTrue($container->hasDefinition('request.add_request_formats_listener'), '->registerRequestConfiguration() loads request.xml');
        $listenerDef = $container->getDefinition('request.add_request_formats_listener');
        $this->assertEquals(['csv' => ['text/csv', 'text/plain'], 'pdf' => ['application/pdf']], $listenerDef->getArgument(0));
    }

    public function testEmptyRequestFormats()
    {
        $container = $this->createContainerFromFile('request');

        $this->assertFalse($container->hasDefinition('request.add_request_formats_listener'), '->registerRequestConfiguration() does not load request.xml when no request formats are defined');
    }

    public function testRequestAndResponseSerializersDefaultToTheSerializerService()
    {
        $container = $this->createContainerFromFile('default_config', [], true, false);
        $container->register('serializer');
        $container->compile();

        $this->assertEquals(new Reference('serializer'), $container->getDefinition('argument_resolver.request_payload')->getArgument(0));
        $this->assertEquals(new ServiceClosureArgument(new Reference('serializer', ContainerInterface::NULL_ON_INVALID_REFERENCE)), $container->getDefinition('serialize_controller_result_listener')->getArgument(0));
    }

    public function testRequestAndResponseSerializers()
    {
        $container = $this->createContainerFromFile('request_response_serializer', [], true, false);
        $container->register('serializer');
        $container->compile();

        $this->assertEquals(new Reference('serializer.request'), $container->getDefinition('argument_resolver.request_payload')->getArgument(0));
        $this->assertEquals(new ServiceClosureArgument(new Reference('serializer.response')), $container->getDefinition('serialize_controller_result_listener')->getArgument(0));
    }

    public function testEmptySerializerIdsAreNotIgnored()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'request' => ['serializer' => ''],
                'response' => ['serializer' => ''],
            ]);
        }, [], false);
        $container->register('serializer');
        $container->compile();

        $this->assertEquals(new Reference(''), $container->getDefinition('argument_resolver.request_payload')->getArgument(0));
        $this->assertEquals(new ServiceClosureArgument(new Reference('')), $container->getDefinition('serialize_controller_result_listener')->getArgument(0));
    }

    public function testSerializeControllerResultTypeCacheIsDisabledInDebug()
    {
        foreach ([true, false] as $debug) {
            $container = $this->createContainer(['kernel.debug' => $debug]);
            (new FrameworkExtension())->load([], $container);

            $this->assertSame(!$debug, $container->hasDefinition('serialize_controller_result_listener.cache_warmer'));
            $this->assertSame(!$debug, $container->hasDefinition('serialize_controller_result_listener.type_cache'));
            $this->assertSame(!$debug, $container->hasDefinition('cache.serialize_controller_result'));
        }
    }

    public function testSerializeControllerResultTypeCacheRequiresTheJsonStreamer()
    {
        foreach ([true, false] as $jsonStreamer) {
            $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) use ($jsonStreamer) {
                $container->loadFromExtension('framework', [
                    'http_method_override' => false,
                    'handle_all_throwables' => true,
                    'php_errors' => ['log' => true],
                ]);

                if ($jsonStreamer) {
                    $container->register('json_streamer.stream_writer');
                }
            });

            $this->assertSame($jsonStreamer, $container->hasDefinition('serialize_controller_result_listener.cache_warmer'));
            $this->assertSame($jsonStreamer, $container->hasDefinition('serialize_controller_result_listener.type_cache'));
            $this->assertSame($jsonStreamer, $container->hasDefinition('cache.serialize_controller_result'));
        }
    }

    public function testRequestSerializerWithoutTheSerializerService()
    {
        $container = $this->createContainerFromFile('request_serializer_without_serializer', [], true, false);
        $container->register('app.serializer');
        $container->compile();

        $resolver = $container->getDefinition('argument_resolver.request_payload');
        $this->assertFalse($container->has('serializer'));
        $this->assertFalse($resolver->hasErrors());
        $this->assertTrue($resolver->hasTag('kernel.event_subscriber'));
        $this->assertEquals(new Reference('app.serializer'), $resolver->getArgument(0));
    }

    public function testFormDataClassAttributeAutoconfiguration()
    {
        $container = $this->createContainerFromFile('full', [], true, false);
        $container->compile();

        $configurators = $container->getAttributeAutoconfigurators()[AsFormType::class] ?? [];
        $this->assertCount(1, $configurators);

        $definition = new ChildDefinition('');
        $configurators[0]($definition);

        $this->assertSame([[]], $definition->getTag('form.data_class'));
        $this->assertCount(1, $definition->getTag('container.excluded'));
    }

    public function testFormTypeGuesserReadingTheDeclaredTypeOfProperties()
    {
        $container = $this->createContainerFromFile('full');

        $definition = $container->getDefinition('form.type_guesser.type_info');

        $this->assertSame(TypeInfoFormTypeGuesser::class, $definition->getClass());
        $this->assertTrue($definition->hasTag('form.type_guesser'));
        $this->assertEquals(new Reference('form.type_guesser.type_info.cache', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(1));

        $cache = $container->getDefinition('form.type_guesser.type_info.cache');
        $this->assertSame([PhpArrayAdapter::class, 'create'], $cache->getFactory());
        $this->assertEquals(new Reference('cache.form'), $cache->getArgument(1));
        $this->assertTrue($container->hasDefinition('cache.form'));

        $warmer = $container->getDefinition('form.type_guesser.type_info.cache_warmer');
        $this->assertSame(TypeInfoFormTypeGuesserCacheWarmer::class, $warmer->getClass());
        $this->assertTrue($warmer->hasTag('kernel.cache_warmer'));
        $this->assertSame($cache->getArgument(0), $warmer->getArgument(1));
    }

    public function testFormTypeGuesserReadingTheDeclaredTypeOfPropertiesIsNotCachedInDebug()
    {
        $container = $this->createContainerFromFile('full', ['kernel.debug' => true]);

        $this->assertFalse($container->hasDefinition('form.type_guesser.type_info.cache_warmer'));
        $this->assertFalse($container->hasDefinition('form.type_guesser.type_info.cache'));
        $this->assertFalse($container->hasDefinition('cache.form'));
    }

    public function testDoctrineMappedClassAttributesAreForwardedToTheTag()
    {
        $container = $this->createContainerFromFile('default_config', [], true, false);
        $container->compile();

        foreach ([Entity::class, MappedSuperclass::class] as $attribute) {
            $configurators = $container->getAttributeAutoconfigurators()[$attribute] ?? [];
            $this->assertCount(1, $configurators);

            $definition = new ChildDefinition('');
            $configurators[0]($definition);

            $this->assertCount(1, $definition->getTag('container.excluded'));
            $this->assertSame([[]], $definition->getTag('doctrine.orm.entity'));
        }
    }

    public function testTranslator()
    {
        $container = $this->createContainerFromFile('legacy_translator', [], true, true, null, [new TranslationBundle()->getContainerExtension()]);
        $this->assertTrue($container->hasDefinition('translator.default'), '->registerTranslatorConfiguration() loads translation.php');
        $this->assertSame('translator.default', (string) $container->getAlias('translator'), '->registerTranslatorConfiguration() redefines translator service from identity to real translator');
        $options = $container->getDefinition('translator.default')->getArgument(4);

        $this->assertArrayHasKey('cache_dir', $options);
        $this->assertSame($container->getParameter('kernel.cache_dir').'/translations', $options['cache_dir']);

        $files = \array_map('realpath', $options['resource_files']['en']);
        $ref = new \ReflectionClass(Validation::class);
        $this->assertContains(
            strtr(\dirname($ref->getFileName()).'/Resources/translations/validators.en.xlf', '/', \DIRECTORY_SEPARATOR),
            $files,
            '->registerTranslatorConfiguration() finds Validator translation resources'
        );
        $ref = new \ReflectionClass(Form::class);
        $this->assertContains(
            strtr(\dirname($ref->getFileName()).'/Resources/translations/validators.en.xlf', '/', \DIRECTORY_SEPARATOR),
            $files,
            '->registerTranslatorConfiguration() finds Form translation resources'
        );
        $ref = new \ReflectionClass(AuthenticationEvents::class);
        $this->assertContains(
            strtr(\dirname($ref->getFileName()).'/Resources/translations/security.en.xlf', '/', \DIRECTORY_SEPARATOR),
            $files,
            '->registerTranslatorConfiguration() finds Security translation resources'
        );
        $this->assertContains(
            strtr(__DIR__.'/Fixtures/translations/test_paths.en.yml', '/', \DIRECTORY_SEPARATOR),
            $files,
            '->registerTranslatorConfiguration() finds translation resources in custom paths'
        );
        $this->assertContains(
            strtr(__DIR__.'/translations/test_default.en.xlf', '/', \DIRECTORY_SEPARATOR),
            $files,
            '->registerTranslatorConfiguration() finds translation resources in default path'
        );
        $this->assertContains(
            strtr(__DIR__.'/Fixtures/translations/domain.with.dots.en.yml', '/', \DIRECTORY_SEPARATOR),
            $files,
            '->registerTranslatorConfiguration() finds translation resources with dots in domain'
        );
        $this->assertContains(strtr(__DIR__.'/translations/security.en.yaml', '/', \DIRECTORY_SEPARATOR), $files);

        $positionOverridingTranslationFile = array_search(strtr(realpath(__DIR__.'/translations/security.en.yaml'), '/', \DIRECTORY_SEPARATOR), $files);

        if (false !== $positionCoreTranslationFile = array_search(strtr(realpath(__DIR__.'/../../../../Component/Security/Core/Resources/translations/security.en.xlf'), '/', \DIRECTORY_SEPARATOR), $files)) {
            $this->assertContains(strtr(realpath(__DIR__.'/../../../../Component/Security/Core/Resources/translations/security.en.xlf'), '/', \DIRECTORY_SEPARATOR), $files);
        } else {
            $this->assertContains(strtr(realpath(__DIR__.'/../../vendor/symfony/security-core/Resources/translations/security.en.xlf'), '/', \DIRECTORY_SEPARATOR), $files);

            $positionCoreTranslationFile = array_search(strtr(realpath(__DIR__.'/../../vendor/symfony/security-core/Resources/translations/security.en.xlf'), '/', \DIRECTORY_SEPARATOR), $files);
        }

        $this->assertGreaterThan($positionCoreTranslationFile, $positionOverridingTranslationFile);

        $calls = $container->getDefinition('translator.default')->getMethodCalls();
        $this->assertEquals(['fr'], $calls[1][1][0]);

        $nonExistingDirectories = array_filter(
            $options['scanned_directories'],
            static fn ($directory) => !file_exists($directory)
        );

        $this->assertNotEmpty($nonExistingDirectories, 'FrameworkBundle should pass non existing directories to Translator');

        $this->assertSame('Fixtures/translations', $options['cache_vary']['scanned_directories'][3]);

        if (class_exists(XliffUpdateSourcesCommand::class)) {
            $this->assertSame(
                [__DIR__.'/Fixtures/translations', __DIR__.'/translations'],
                $container->getParameterBag()->resolveValue($container->getDefinition('console.command.translation_xliff_update_sources')->getArgument(3)),
                '->registerTranslatorConfiguration() passes only app-owned paths to the XLIFF source updater'
            );
        }
    }

    public function testTranslatorProvidersMergedEnabledLocales()
    {
        $container = $this->createContainerFromFile('legacy_translator_providers', [], true, true, null, [new TranslationBundle()->getContainerExtension()]);
        $this->assertSame(['es', 'en', 'fr', 'de', 'pl'], $container->getDefinition('console.command.translation_pull')->getArgument(5));
        $this->assertSame(['es', 'en', 'fr', 'de', 'pl'], $container->getDefinition('console.command.translation_push')->getArgument(3));
    }

    public function testTranslatorMultipleFallbacks()
    {
        $container = $this->createContainerFromFile('legacy_translator_fallbacks', [], true, true, null, [new TranslationBundle()->getContainerExtension()]);

        $calls = $container->getDefinition('translator.default')->getMethodCalls();
        $this->assertEquals(['en', 'fr'], $calls[1][1][0]);
    }

    public function testTranslatorCacheDirDisabled()
    {
        $container = $this->createContainerFromFile('legacy_translator_cache_dir_disabled', [], true, true, null, [new TranslationBundle()->getContainerExtension()]);
        $options = $container->getDefinition('translator.default')->getArgument(4);
        $this->assertNull($options['cache_dir']);
    }

    public function testTranslatorGlobals()
    {
        $container = $this->createContainerFromFile('legacy_translator_globals', [], true, true, null, [new TranslationBundle()->getContainerExtension()]);

        $calls = $container->getDefinition('translator.default')->getMethodCalls();

        $this->assertCount(5, $calls);
        $this->assertSame(
            ['addGlobalParameter', ['%%app_name%%', 'My application']],
            $calls[2],
        );
        $this->assertSame(
            ['addGlobalParameter', ['{app_version}', '1.2.3']],
            $calls[3],
        );
        $this->assertEquals(
            ['addGlobalParameter', ['{url}', new Definition(TranslatableMessage::class, ['url', ['scheme' => 'https://'], 'global'])]],
            $calls[4],
        );
    }

    public function testTranslatorWithoutGlobals()
    {
        $container = $this->createContainerFromFile('legacy_translator_without_globals', [], true, true, null, [new TranslationBundle()->getContainerExtension()]);

        $calls = $container->getDefinition('translator.default')->getMethodCalls();

        $this->assertCount(2, $calls);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testFileLinkFormat()
    {
        if (\ini_get('xdebug.file_link_format') || get_cfg_var('xdebug.file_link_format')) {
            $this->markTestSkipped('A custom file_link_format is defined.');
        }

        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.2: Setting the "framework.ide" configuration option is deprecated, use the "SYMFONY_IDE" env var instead.');

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'ide' => 'file%%link%%format',
            ]);
        });

        $this->assertEquals('file%link%format', $container->getParameter('debug.file_link_format'));
    }

    public function testValidationPaths()
    {
        require_once __DIR__.'/Fixtures/TestBundle/TestBundle.php';

        $container = $this->createContainerFromFile('legacy_validation_attributes', [
            'kernel.bundles' => ['TestBundle' => 'Symfony\\Bundle\\FrameworkBundle\\Tests\\TestBundle'],
            'kernel.bundles_metadata' => ['TestBundle' => ['namespace' => 'Symfony\\Bundle\\FrameworkBundle\\Tests', 'path' => __DIR__.'/Fixtures/TestBundle']],
        ], true, true, null, [new ValidationBundle()->getContainerExtension()]);

        $calls = $container->getDefinition('validator.builder')->getMethodCalls();

        $this->assertCount(11, $calls);
        $this->assertSame('addXmlMappings', $calls[4][0]);
        $this->assertSame('addYamlMappings', $calls[5][0]);
        $this->assertSame('addMappedClasses', $calls[6][0]);
        $this->assertSame('enableAttributeMapping', $calls[7][0]);
        $this->assertSame('addMethodMapping', $calls[8][0]);
        $this->assertSame(['loadValidatorMetadata'], $calls[8][1]);
        $this->assertSame('setMappingCache', $calls[9][0]);
        $this->assertEquals([new Reference('validator.mapping.cache.adapter')], $calls[9][1]);
        $this->assertSame('setSharedMetadataKey', $calls[10][0]);
        $this->assertEquals([new Parameter('container.build_id')], $calls[10][1]);

        $xmlMappings = $calls[4][1][0];

        if (!(new \ReflectionClass(Form::class))->getAttributes(Traverse::class)) {
            try {
                // Testing symfony/symfony
                $this->assertStringEndsWith('Component'.\DIRECTORY_SEPARATOR.'Form/Resources/config/validation.xml', $xmlMappings[0]);
            } catch (\Exception $e) {
                // Testing symfony/framework-bundle with deps=high
                $this->assertStringEndsWith('symfony'.\DIRECTORY_SEPARATOR.'form/Resources/config/validation.xml', $xmlMappings[0]);
            }
            array_shift($xmlMappings);
        }
        $this->assertCount(2, $xmlMappings);
        $this->assertStringEndsWith('TestBundle/Resources/config/validation.xml', $xmlMappings[0]);

        $yamlMappings = $calls[5][1][0];
        $this->assertCount(1, $yamlMappings);
        $this->assertStringEndsWith('TestBundle/Resources/config/validation.yml', $yamlMappings[0]);
    }

    public function testValidationPathsUsingCustomBundlePath()
    {
        require_once __DIR__.'/Fixtures/CustomPathBundle/src/CustomPathBundle.php';

        $container = $this->createContainerFromFile('legacy_validation_attributes', [
            'kernel.bundles' => ['CustomPathBundle' => 'Symfony\\Bundle\\FrameworkBundle\\Tests\\CustomPathBundle'],
            'kernel.bundles_metadata' => ['TestBundle' => ['namespace' => 'Symfony\\Bundle\\FrameworkBundle\\Tests', 'path' => __DIR__.'/Fixtures/CustomPathBundle']],
        ], true, true, null, [new ValidationBundle()->getContainerExtension()]);

        $calls = $container->getDefinition('validator.builder')->getMethodCalls();
        $xmlMappings = $calls[4][1][0];

        if (!(new \ReflectionClass(Form::class))->getAttributes(Traverse::class)) {
            try {
                // Testing symfony/symfony
                $this->assertStringEndsWith('Component'.\DIRECTORY_SEPARATOR.'Form/Resources/config/validation.xml', $xmlMappings[0]);
            } catch (\Exception $e) {
                // Testing symfony/framework-bundle with deps=high
                $this->assertStringEndsWith('symfony'.\DIRECTORY_SEPARATOR.'form/Resources/config/validation.xml', $xmlMappings[0]);
            }
            array_shift($xmlMappings);
        }
        $this->assertCount(2, $xmlMappings);
        $this->assertStringEndsWith('CustomPathBundle/Resources/config/validation.xml', $xmlMappings[0]);

        $yamlMappings = $calls[5][1][0];
        $this->assertCount(1, $yamlMappings);
        $this->assertStringEndsWith('CustomPathBundle/Resources/config/validation.yml', $yamlMappings[0]);
    }

    public function testValidationTranslationDomain()
    {
        $container = $this->createContainerFromFile('legacy_validation_translation_domain', [], true, true, null, [new ValidationBundle()->getContainerExtension()]);

        $this->assertSame('messages', $container->getParameter('validator.translation_domain'));
    }

    public function testValidationMapping()
    {
        $container = $this->createContainerFromFile('legacy_validation_mapping', [], true, true, null, [new ValidationBundle()->getContainerExtension()]);

        $calls = $container->getDefinition('validator.builder')->getMethodCalls();

        $this->assertSame('addXmlMappings', $calls[4][0]);

        $this->assertSame('addYamlMappings', $calls[5][0]);
        $this->assertCount(3, $calls[5][1][0]);
        $this->assertStringContainsString('foo.yml', $calls[5][1][0][0]);
        $this->assertStringContainsString('validation.yml', $calls[5][1][0][1]);
        $this->assertStringContainsString('validation.yaml', $calls[5][1][0][2]);
    }

    public function testFormsCanBeEnabledWithoutCsrfProtection()
    {
        $container = $this->createContainerFromFile('form_no_csrf');

        $this->assertFalse($container->getParameter('form.type_extension.csrf.enabled'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testFormsCanBeEnabledWithoutValidation(bool $validation)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) use ($validation) {
            $container->registerExtension(new ValidationBundle()->getContainerExtension());
            $container->loadFromExtension('framework', [
                'form' => ['csrf_protection' => false],
                'validation' => $validation,
            ]);
        });

        $this->assertTrue($container->hasDefinition('form.factory'));
        $this->assertSame($validation, $container->hasDefinition('form.type_extension.form.validator'));
        $this->assertSame($validation, $container->hasDefinition('form.type_guesser.validator'));
    }

    public function testFormCsrfFieldAttr()
    {
        $container = $this->createContainerFromFile('form_csrf_field_attr');

        $expected = [
            'data-foo' => 'bar',
            'data-bar' => 'baz',
        ];
        $this->assertSame($expected, $container->getParameter('form.type_extension.csrf.field_attr'));
        $this->assertSame('%form.type_extension.csrf.field_attr%', $container->getDefinition('twig.runtime.security_csrf')->getArgument(1));
    }

    public function testCsrfRuntimeGetsTheDefaultCsrfFieldAttrWithoutFormCsrfProtection()
    {
        $container = $this->createContainerFromClosure(static function ($container) {
            $container->loadFromExtension('framework', [
                'csrf_protection' => true,
                'form' => ['csrf_protection' => false],
                'session' => ['storage_factory_id' => 'session.storage.factory.native'],
            ]);
        });

        $this->assertFalse($container->hasParameter('form.type_extension.csrf.field_attr'));
        $this->assertSame(['data-controller' => 'csrf-protection'], $container->getDefinition('twig.runtime.security_csrf')->getArgument(1));
    }

    public function testStopwatchEnabledWithDebugModeEnabled()
    {
        $container = $this->createContainerFromFile('default_config', [
            'kernel.container_class' => 'foo',
            'kernel.debug' => true,
        ]);

        $this->assertTrue($container->has('debug.stopwatch'));
    }

    public function testStopwatchEnabledWithDebugModeDisabled()
    {
        $container = $this->createContainerFromFile('default_config', [
            'kernel.container_class' => 'foo',
        ]);

        $this->assertTrue($container->has('debug.stopwatch'));
    }

    /**
     * @see https://github.com/symfony/symfony/issues/54478
     */
    public function testPropertyInfoConfigurationIsForwardedToPropertyInfoBundle()
    {
        $container = $this->createContainerFromFile('legacy_property_info');

        $this->assertTrue($container->has('property_info'));
        $this->assertFalse($container->has('property_info.constructor_extractor'));
    }

    public function testEventDispatcherService()
    {
        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret']);
        $container->registerExtension(new FrameworkExtension());
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([new LoggerPass()]);
        $this->loadFromFile($container, 'default_config');
        $container
            ->register('foo', \stdClass::class)
            ->setPublic(true)
            ->setProperty('dispatcher', new Reference('event_dispatcher'));
        $container->compile();
        $this->assertInstanceOf(EventDispatcherInterface::class, $container->get('foo')->dispatcher);
    }

    public function testCacheConfigurationIsForwardedToCacheBundle()
    {
        $container = $this->createContainerFromFile('legacy_cache');

        $this->assertSame('my-app', $container->getParameter('cache.prefix.seed'));
        $this->assertSame('cache.adapter.array', $container->getDefinition('cache.app')->getParent());
        $this->assertSame('cache.app', (string) $container->getAlias('test_cache_app'));
    }

    #[DataProvider('provideSectionCachePools')]
    public function testTheSectionPoolsAreRegisteredAlongsideTheirSection(string $file, string $id)
    {
        $this->assertTrue($this->createContainerFromFile($file)->has($id));
        $this->assertFalse($this->createContainerFromFile('cache_pools_without_sections')->has($id));
    }

    public static function provideSectionCachePools(): iterable
    {
        yield ['full', 'cache.property_info'];
        yield ['section_cache_pools', 'cache.messenger.restart_workers_signal'];
        yield ['section_cache_pools', 'cache.scheduler'];
        yield ['asset_mapper_without_assets', 'cache.asset_mapper'];
    }

    public function testCacheDefaultRedisProvider()
    {
        $container = $this->createContainerFromFile('cache');

        $redisUrl = 'redis://localhost';
        $providerId = '.cache_connection.'.ContainerBuilder::hash($redisUrl);

        $this->assertTrue($container->hasDefinition($providerId));

        $url = $container->getDefinition($providerId)->getArgument(0);

        $this->assertSame($redisUrl, $url);
    }

    public function testCacheDefaultProviderDeducesTheAdapterFromTheDsn()
    {
        $container = $this->createContainerFromFile('cache_default_provider');

        $pool = $container->getDefinition('cache.app');
        $this->assertSame([AbstractAdapter::class, 'createAdapter'], $pool->getFactory());
        $this->assertStringStartsWith('.cache_connection.', (string) $pool->getArgument(0));

        $connection = $container->getDefinition((string) $pool->getArgument(0));
        $this->assertSame([AbstractAdapter::class, 'createConnection'], $connection->getFactory());
        $this->assertStringContainsString('APP_CACHE_DSN', $connection->getArgument(0));

        // cache.system keeps its own adapter, the DSN only applies to cache.app
        $this->assertNull($container->getDefinition('cache.system')->getFactory());
    }

    public function testCachePoolProviderWithoutAdapterDeducesTheAdapterFromTheDsn()
    {
        $container = $this->createContainerFromFile('cache_default_provider');

        $pool = $container->getDefinition('my_pool');
        $this->assertSame([AbstractAdapter::class, 'createAdapter'], $pool->getFactory());

        $connection = $container->getDefinition((string) $pool->getArgument(0));
        $this->assertSame('memcached://localhost', $connection->getArgument(0));
    }

    public function testCacheDefaultMongodbProvider()
    {
        $container = $this->createContainerFromFile('cache_mongodb');

        foreach (['cache.adapter.mongodb', 'cache.adapter.mongodb_tag_aware'] as $id) {
            $this->assertTrue($container->hasDefinition($id), \sprintf('"%s" should be a service, not an alias.', $id));
            $this->assertSame('cache.default_mongodb_provider', $container->getDefinition($id)->getTag('cache.pool')[0]['provider']);
        }

        $dsn = 'mongodb://localhost:27017/db?collection=cache';
        $providerId = '.cache_connection.'.ContainerBuilder::hash($dsn);

        $this->assertTrue($container->hasDefinition($providerId));

        $connection = $container->getDefinition($providerId);
        $this->assertSame([AbstractAdapter::class, 'createConnection'], $connection->getFactory());
        $this->assertSame($dsn, $connection->getArgument(0));
    }

    public function testCacheMongodbPoolDeducesTheAdapterFromTheDsn()
    {
        $container = $this->createContainerFromFile('cache_mongodb');

        $pool = $container->getDefinition('my_mongodb_pool');
        $this->assertSame([AbstractAdapter::class, 'createAdapter'], $pool->getFactory());

        $connection = $container->getDefinition((string) $pool->getArgument(0));
        $this->assertSame('mongodb://localhost:27017/db?collection=pool', $connection->getArgument(0));
    }

    public function testCacheDefaultValkeyProvider()
    {
        $container = $this->createContainerFromFile('cache');

        foreach (['cache.adapter.valkey', 'cache.adapter.valkey_tag_aware'] as $id) {
            $this->assertTrue($container->hasDefinition($id), \sprintf('"%s" should be a service, not an alias.', $id));
            $this->assertSame('cache.default_valkey_provider', $container->getDefinition($id)->getTag('cache.pool')[0]['provider']);
        }

        $valkeyUrl = 'valkey://valkey-host';
        $providerId = '.cache_connection.'.ContainerBuilder::hash($valkeyUrl);

        $this->assertTrue($container->hasDefinition($providerId));
        $this->assertSame($valkeyUrl, $container->getDefinition($providerId)->getArgument(0));
    }

    public function testCachePoolServices()
    {
        $container = $this->createContainerFromFile('cache', [], true, false);
        $container->setParameter('cache.prefix.seed', 'test');
        $container->addCompilerPass(new CachePoolPass());
        $container->compile();

        $this->assertCachePoolServiceDefinitionIsCreated($container, 'cache.foo', 'cache.adapter.apcu', 30);
        $this->assertCachePoolServiceDefinitionIsCreated($container, 'cache.baz', 'cache.adapter.filesystem', 7);
        $this->assertCachePoolServiceDefinitionIsCreated($container, 'cache.foobar', 'cache.adapter.psr6', 10);
        $this->assertCachePoolServiceDefinitionIsCreated($container, 'cache.def', 'cache.app', 'PT11S');
        $this->assertCachePoolServiceDefinitionIsCreated($container, 'cache.expr', 'cache.app', '13 seconds');

        $chain = $container->getDefinition('cache.chain');

        $this->assertSame(ChainAdapter::class, $chain->getClass());

        $this->assertEquals([[new Reference('.cache.chain.chained.0'), new Reference('.cache.chain.chained.1'), new Reference('.cache.chain.chained.2')], 12], $chain->getArguments());

        $expectedSeed = $container->getDefinition('.cache.chain.chained.1')->getArgument(0);
        $expected = [
            '.cache.chain.chained.0' => (new ChildDefinition('cache.adapter.array'))
                ->replaceArgument(0, 12),
            '.cache.chain.chained.1' => (new ChildDefinition('cache.adapter.filesystem'))
                ->replaceArgument(0, $expectedSeed)
                ->replaceArgument(1, 12),
            '.cache.chain.chained.2' => (new ChildDefinition('cache.adapter.redis'))
                ->replaceArgument(0, new Reference('.cache_connection.'.(\count((new \ReflectionMethod(ContainerConfigurator::class, 'extension'))->getParameters()) > 2 ? 'U5HliuY' : 'kYdiLgf')))
                ->replaceArgument(1, $expectedSeed)
                ->replaceArgument(2, 12),
        ];
        foreach ($expected as $id => $adapter) {
            $this->assertEquals($adapter->setPublic(false)->setShared(true)->addTag('kernel.reset', ['method' => 'reset', 'on_shutdown' => 'flag']), $container->getDefinition($id));
        }

        // Test "tags: true" wrapping logic
        $tagAwareDefinition = $container->getDefinition('cache.ccc');
        $this->assertSame(TagAwareAdapter::class, $tagAwareDefinition->getClass());
        $this->assertCachePoolServiceDefinitionIsCreated($container, (string) $tagAwareDefinition->getArgument(0), 'cache.adapter.array', 410);

        $this->assertEquals([
            ['setLogger', [new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]],
        ], $tagAwareDefinition->getMethodCalls());
        $this->assertSame([['channel' => 'cache']], $tagAwareDefinition->getTag('monolog.logger'));
    }

    public function testRedisTagAwareAdapter()
    {
        $container = $this->createContainerFromFile('cache', [], true);

        $aliasesForArguments = [];
        $argNames = [
            'cacheRedisTagAwareFoo',
            'cacheRedisTagAwareFoo2',
            'cacheRedisTagAwareBar',
            'cacheRedisTagAwareBar2',
            'cacheRedisTagAwareBaz',
            'cacheRedisTagAwareBaz2',
        ];
        foreach ($argNames as $argumentName) {
            $aliasesForArguments[] = \sprintf('%s $%s', TagAwareCacheInterface::class, $argumentName);
            $aliasesForArguments[] = \sprintf('%s $%s', CacheInterface::class, $argumentName);
            $aliasesForArguments[] = \sprintf('%s $%s', CacheItemPoolInterface::class, $argumentName);
        }

        foreach ($aliasesForArguments as $aliasForArgumentStr) {
            $aliasForArgument = $container->getAlias($aliasForArgumentStr);
            $this->assertNotNull($aliasForArgument, \sprintf("No alias found for '%s'", $aliasForArgumentStr));

            $def = $container->getDefinition((string) $aliasForArgument);
            $this->assertInstanceOf(ChildDefinition::class, $def, \sprintf("No definition found for '%s'", $aliasForArgumentStr));

            $defParent = $container->getDefinition($def->getParent());
            if ($defParent instanceof ChildDefinition) {
                $defParent = $container->getDefinition($defParent->getParent());
            }

            $this->assertSame(RedisTagAwareAdapter::class, $defParent->getClass(), \sprintf("'%s' is not %s", $aliasForArgumentStr, RedisTagAwareAdapter::class));
        }
    }

    public function testPdoTagAwareAdapter()
    {
        $container = $this->createContainerFromFile('cache_pdo_tag_aware', [], true);

        $argNames = [
            'cachePdoTagAwareFoo',
            'cachePdoTagAwareFoo2',
            'cachePdoTagAwareBar',
            'cachePdoTagAwareBar2',
            'cachePdoTagAwareBaz',
            'cachePdoTagAwareBaz2',
        ];
        foreach ($argNames as $argumentName) {
            foreach ([TagAwareCacheInterface::class, CacheInterface::class, CacheItemPoolInterface::class] as $alias) {
                $aliasForArgumentStr = \sprintf('%s $%s', $alias, $argumentName);
                $aliasForArgument = $container->getAlias($aliasForArgumentStr);
                $this->assertNotNull($aliasForArgument, \sprintf("No alias found for '%s'", $aliasForArgumentStr));

                $def = $container->getDefinition((string) $aliasForArgument);
                $this->assertInstanceOf(ChildDefinition::class, $def, \sprintf("No definition found for '%s'", $aliasForArgumentStr));

                $defParent = $container->getDefinition($def->getParent());
                if ($defParent instanceof ChildDefinition) {
                    $defParent = $container->getDefinition($defParent->getParent());
                }

                $this->assertSame(PdoTagAwareAdapter::class, $defParent->getClass(), \sprintf("'%s' is not %s", $aliasForArgumentStr, PdoTagAwareAdapter::class));
            }
        }
    }

    #[DataProvider('appRedisTagAwareConfigProvider')]
    public function testAppRedisTagAwareAdapter(string $configFile)
    {
        $container = $this->createContainerFromFile($configFile);

        foreach ([TagAwareCacheInterface::class, CacheInterface::class, CacheItemPoolInterface::class] as $alias) {
            $def = $container->findDefinition($alias);

            while ($def instanceof ChildDefinition) {
                $def = $container->getDefinition($def->getParent());
            }

            $this->assertSame(RedisTagAwareAdapter::class, $def->getClass());
        }
    }

    public static function appRedisTagAwareConfigProvider(): array
    {
        return [
            ['cache_app_redis_tag_aware'],
            ['cache_app_redis_tag_aware_pool'],
        ];
    }

    public function testCacheTaggableTagAppliedToPools()
    {
        $container = $this->createContainerFromFile('cache');

        $servicesToCheck = [
            'cache.app.taggable' => 'cache.app',
            'cache.redis_tag_aware.bar' => 'cache.redis_tag_aware.bar',
            '.cache.foobar.taggable' => 'cache.foobar',
        ];

        foreach ($servicesToCheck as $id => $expectedPool) {
            $this->assertTrue($container->hasDefinition($id));

            $def = $container->getDefinition($id);

            $this->assertTrue($def->hasTag('cache.taggable'));
            $this->assertSame($expectedPool, $def->getTag('cache.taggable')[0]['pool'] ?? null);
        }
    }

    #[DataProvider('appRedisTagAwareConfigProvider')]
    public function testCacheTaggableTagAppliedToRedisAwareAppPool(string $configFile)
    {
        $container = $this->createContainerFromFile($configFile);

        $def = $container->getDefinition('cache.app');

        $this->assertTrue($def->hasTag('cache.taggable'));
        $this->assertSame('cache.app', $def->getTag('cache.taggable')[0]['pool'] ?? null);
    }

    public function testCachePoolInvalidateTagsCommandRegistered()
    {
        $container = $this->createContainerFromFile('cache');
        $this->assertTrue($container->hasDefinition('console.command.cache_pool_invalidate_tags'));

        $locator = $container->getDefinition('console.command.cache_pool_invalidate_tags')->getArgument(0);
        $this->assertInstanceOf(ServiceLocatorArgument::class, $locator);

        $iterator = $locator->getTaggedIteratorArgument();
        $this->assertInstanceOf(TaggedIteratorArgument::class, $iterator);

        $this->assertSame('cache.taggable', $iterator->getTag());
        $this->assertSame('pool', $iterator->getIndexAttribute());
        $this->assertTrue($iterator->needsIndexes());
    }

    public function testCachePoolClearerIsRegisteredInDebugWithoutTheProfiler()
    {
        $container = $this->createContainerFromFile('default_config', ['kernel.debug' => true, 'kernel.container_class' => __CLASS__]);

        $this->assertFalse($container->hasDefinition('data_collector.cache'));
        $this->assertTrue($container->hasDefinition('cache_pool_clearer.cache_warmer'));
    }

    public function testCachePoolClearerIsNotRegisteredWithoutDebug()
    {
        $container = $this->createContainerFromFile('default_config', ['kernel.debug' => false, 'kernel.container_class' => __CLASS__]);

        $this->assertFalse($container->hasDefinition('cache_pool_clearer.cache_warmer'));
    }

    public function testNullRobotsTagSettingFollowsDebug()
    {
        foreach ([true, false] as $debug) {
            $container = $this->createContainer(['kernel.debug' => $debug]);
            (new FrameworkExtension())->load([['disallow_search_engine_index' => null]], $container);

            $this->assertSame($debug, $container->has('disallow_search_engine_index_response_listener'));
        }
    }

    #[TestWith(['true', true])]
    #[TestWith(['false', false])]
    public function testTheEnvVarOfTheRobotsTagOptionIsResolvedWhenTheContainerIsCompiled(string $env, bool $enabled)
    {
        $_ENV['FRAMEWORK_DISALLOW_SEARCH_ENGINE_INDEX'] = $env;

        try {
            $container = $this->createContainerFromClosure(static function ($container) {
                $container->loadFromExtension('framework', [
                    'disallow_search_engine_index' => '%env(bool:FRAMEWORK_DISALLOW_SEARCH_ENGINE_INDEX)%',
                ]);
            }, ['kernel.debug' => !$enabled]);
        } finally {
            unset($_ENV['FRAMEWORK_DISALLOW_SEARCH_ENGINE_INDEX']);
        }

        $this->assertSame($enabled, $container->has('disallow_search_engine_index_response_listener'));
    }

    public function testSessionCookieSecureAuto()
    {
        $container = $this->createContainerFromFile('session_cookie_secure_auto');

        $expected = ['session_factory', 'logger', 'session_collector', 'request_stack'];
        $this->assertEquals($expected, array_keys($container->getDefinition('session_listener')->getArgument(0)->getValues()));
    }

    public function testSessionCookieSecureResolvesEnvVars()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'session' => ['cookie_secure' => '%env(SESSION_COOKIE_SECURE)%'],
            ]);
        }, ['env(SESSION_COOKIE_SECURE)' => 'auto']);

        $this->assertTrue($container->getDefinition('session.storage.factory.native')->getArgument(3));
        $this->assertTrue($container->getDefinition('session.storage.factory.php_bridge')->getArgument(2));
        $this->assertSame('auto', $container->getParameter('session.storage.options')['cookie_secure']);
    }

    public function testSessionListenerInTestMode()
    {
        $container = $this->createContainer();
        (new FrameworkExtension())->load([['test' => true, 'session' => ['storage_factory_id' => 'session.storage.factory.mock_file']]], $container);

        $this->assertSame('test.session.listener', (string) $container->getAlias('session_listener'));

        $expected = ['session_factory', 'logger', 'session_collector', 'request_stack'];
        $this->assertEquals($expected, array_keys($container->findDefinition('session_listener')->getArgument(0)->getValues()));
        $this->assertSame([['method' => 'reset']], $container->findDefinition('session_listener')->getTag('kernel.reset'));
    }

    public function testRobotsTagListenerIsRegisteredInDebugMode()
    {
        $container = $this->createContainer(['kernel.debug' => true]);
        (new FrameworkExtension())->load([], $container);
        $this->assertTrue($container->has('disallow_search_engine_index_response_listener'), 'DisallowRobotsIndexingListener should be registered');

        $definition = $container->getDefinition('disallow_search_engine_index_response_listener');
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'), 'DisallowRobotsIndexingListener should have the correct tag');

        $container = $this->createContainer(['kernel.debug' => true]);
        (new FrameworkExtension())->load([['disallow_search_engine_index' => false]], $container);
        $this->assertFalse(
            $container->has('disallow_search_engine_index_response_listener'),
            'DisallowRobotsIndexingListener should not be registered when explicitly disabled'
        );

        $container = $this->createContainer(['kernel.debug' => false]);
        (new FrameworkExtension())->load([], $container);
        $this->assertFalse($container->has('disallow_search_engine_index_response_listener'), 'DisallowRobotsIndexingListener should NOT be registered');
    }

    public function testHttpClientDefaultOptions()
    {
        $container = $this->createContainerFromFile('http_client_default_options');
        $this->assertTrue($container->hasDefinition('http_client.transport'), '->registerHttpClientConfiguration() loads http_client.xml');

        $defaultOptions = [
            'headers' => [],
            'resolve' => [],
            'extra' => [],
        ];
        $this->assertSame([$defaultOptions, 4, 0], $container->getDefinition('http_client.transport')->getArguments());

        $this->assertTrue($container->getDefinition('http_client')->hasTag('kernel.reset'));

        $this->assertTrue($container->hasDefinition('foo'), 'should have the "foo" service.');
        $definition = $container->getDefinition('foo');
        $this->assertSame(HttpClientInterface::class, $definition->getClass());
        $this->assertTrue($definition->hasTag('http_client.client'));
    }

    public function testScopedHttpClientWithoutQueryOption()
    {
        $container = $this->createContainerFromFile('http_client_scoped_without_query_option');

        $this->assertTrue($container->hasDefinition('foo'), 'should have the "foo" service.');
        $this->assertSame(HttpClientInterface::class, $container->getDefinition('foo')->getClass());
    }

    public function testHttpClientOverrideDefaultOptions()
    {
        $container = $this->createContainerFromFile('http_client_override_default_options');

        $this->assertSame(['foo' => 'bar'], $container->getDefinition('http_client.transport')->getArgument(0)['headers']);
        $this->assertSame(['foo' => 'bar'], $container->getDefinition('http_client.transport')->getArgument(0)['extra']);
        $this->assertSame(4, $container->getDefinition('http_client.transport')->getArgument(1));
        $this->assertSame('http://example.com', $container->getDefinition('foo.scoping')->getArgument(1));

        $expected = [
            'headers' => [
                'bar' => 'baz',
            ],
            'extra' => [
                'bar' => 'baz',
            ],
            'max_connect_duration' => 0.5,
            'query' => [],
            'resolve' => [],
        ];
        $this->assertEquals($expected, $container->getDefinition('foo.scoping')->getArgument(2));
    }

    public function testHttpClientsSharingACachePoolHaveTheirOwnNamespaceInIt()
    {
        if (!class_exists(ChunkCacheItemNotFoundException::class)) {
            $this->markTestSkipped('Caching requires version 7.4+ of the HttpClient component.');
        }

        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret']);
        $container->registerExtension(new FrameworkExtension());
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([new LoggerPass()]);
        $container->loadFromExtension('framework', [
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'http_client' => [
                'mock_response_factory' => 'mock_response_factory',
                'default_options' => [
                    'caching' => ['cache_pool' => 'shared.cache'],
                ],
                'scoped_clients' => [
                    'tenant_a' => [
                        'base_uri' => 'https://api.example.com/',
                        'headers' => ['X-Api-Key' => 'A'],
                        'caching' => ['cache_pool' => 'shared.cache'],
                    ],
                    'tenant_b' => [
                        'base_uri' => 'https://api.example.com/',
                        'headers' => ['X-Api-Key' => 'B'],
                        'caching' => ['cache_pool' => 'shared.cache'],
                    ],
                    'App\Client' => [
                        'base_uri' => 'https://api.example.com/',
                        'headers' => ['X-Api-Key' => 'C'],
                        'caching' => ['cache_pool' => 'shared.cache'],
                    ],
                ],
            ],
        ]);
        $container->register('mock_response_factory')->setSynthetic(true);
        $container->register('shared.cache', TagAwareAdapter::class)->setArguments([new Definition(ArrayAdapter::class)]);
        $container->setAlias('test.default', 'http_client')->setPublic(true);
        $container->setAlias('test.tenant_a', 'tenant_a')->setPublic(true);
        $container->setAlias('test.tenant_b', 'tenant_b')->setPublic(true);
        $container->setAlias('test.tenant_c', 'App\Client')->setPublic(true);
        $container->compile();

        $requestCount = 0;
        $container->set('mock_response_factory', static function (string $method, string $url, array $options) use (&$requestCount) {
            ++$requestCount;

            return new MockResponse('invoices of '.($options['normalized_headers']['x-api-key'][0] ?? 'nobody'), [
                'response_headers' => ['Cache-Control' => 'max-age=60'],
            ]);
        });

        $this->assertSame('invoices of X-Api-Key: A', $container->get('test.tenant_a')->request('GET', 'invoices')->getContent());
        $this->assertSame('invoices of X-Api-Key: B', $container->get('test.tenant_b')->request('GET', 'invoices')->getContent());
        $this->assertSame('invoices of X-Api-Key: C', $container->get('test.tenant_c')->request('GET', 'invoices')->getContent());
        $this->assertSame('invoices of nobody', $container->get('test.default')->request('GET', 'https://api.example.com/invoices')->getContent());
        $this->assertSame('invoices of X-Api-Key: A', $container->get('test.tenant_a')->request('GET', 'invoices')->getContent());
        $this->assertSame('invoices of nobody', $container->get('test.default')->request('GET', 'https://api.example.com/invoices')->getContent());
        $this->assertSame(4, $requestCount);
    }

    public function testCachingHttpClient()
    {
        if (!class_exists(ChunkCacheItemNotFoundException::class)) {
            $this->expectException(LogicException::class);
        }

        $container = $this->createContainerFromFile('http_client_caching');

        $this->assertTrue($container->hasDefinition('http_client.caching'));
        $definition = $container->getDefinition('http_client.caching');
        $this->assertSame(CachingHttpClient::class, $definition->getClass());
        $this->assertSame('http_client', $definition->getDecoratedService()[0]);
        $this->assertCount(5, $arguments = $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('.inner', (string) $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('foo', (string) $arguments[1]);
        $this->assertArrayHasKey('headers', $arguments[2]);
        $this->assertSame(['X-powered' => 'PHP'], $arguments[2]['headers']);
        $this->assertFalse($arguments[3]);
        $this->assertSame(2, $arguments[4]);

        $this->assertTrue($container->hasDefinition('bar.caching'));
        $definition = $container->getDefinition('bar.caching');
        $this->assertSame(CachingHttpClient::class, $definition->getClass());
        $arguments = $definition->getArguments();
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('.inner', (string) $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('baz', (string) $arguments[1]);
        $this->assertSame([], $arguments[2]);
        $scopedClient = $container->getDefinition('bar.scoping');

        $this->assertSame('.inner', (string) $scopedClient->getArgument(0));
        $this->assertSame('bar', $scopedClient->getDecoratedService()[0]);
    }

    public function testScopedHttpClientWithCachingSendsTheOptionsOfTheScopeOnlyToUrlsInTheScope()
    {
        if (!class_exists(ChunkCacheItemNotFoundException::class)) {
            $this->markTestSkipped('Caching requires version 7.4+ of the HttpClient component.');
        }

        $container = $this->createContainer(['kernel.charset' => 'UTF-8', 'kernel.secret' => 'secret']);
        $container->registerExtension(new FrameworkExtension());
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([new LoggerPass()]);
        $container->loadFromExtension('framework', [
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'http_client' => [
                'mock_response_factory' => 'mock_response_factory',
                'scoped_clients' => [
                    'foo' => [
                        'base_uri' => 'https://foo.example.com/api/',
                        'auth_basic' => 'user:pass',
                        'headers' => ['X-Api-Key' => 'SECRET'],
                        'caching' => ['cache_pool' => 'foo.cache'],
                    ],
                ],
            ],
        ]);
        $container->register('mock_response_factory')->setSynthetic(true);
        $container->register('foo.cache', TagAwareAdapter::class)->setArguments([new Definition(ArrayAdapter::class)]);
        $container->setAlias('test.foo', 'foo')->setPublic(true);
        $container->compile();

        $requests = [];
        $container->set('mock_response_factory', static function (string $method, string $url, array $options) use (&$requests) {
            $headers = $options['headers'];
            sort($headers);
            $requests[] = [$url, $headers];

            return new MockResponse();
        });

        $client = $container->get('test.foo');
        $client->request('GET', 'users')->getStatusCode();
        $client->request('GET', 'https://foo.example.com/api/groups')->getStatusCode();
        $client->request('GET', 'https://foo.example.com/admin')->getStatusCode();
        $client->request('GET', 'https://evil.example.com/')->getStatusCode();
        $client->request('GET', '//evil.example.com/path')->getStatusCode();

        $this->assertSame([
            ['https://foo.example.com/api/users', ['Accept: */*', 'Authorization: Basic dXNlcjpwYXNz', 'X-Api-Key: SECRET']],
            ['https://foo.example.com/api/groups', ['Accept: */*', 'Authorization: Basic dXNlcjpwYXNz', 'X-Api-Key: SECRET']],
            ['https://foo.example.com/admin', ['Accept: */*']],
            ['https://evil.example.com/', ['Accept: */*']],
            ['https://evil.example.com/path', ['Accept: */*']],
        ], $requests);
    }

    public function testHttpClientRetry()
    {
        $container = $this->createContainerFromFile('http_client_retry');

        $this->assertSame([429, 500 => ['GET', 'HEAD']], $container->getDefinition('http_client.retry_strategy')->getArgument(0));
        $this->assertSame(100, $container->getDefinition('http_client.retry_strategy')->getArgument(1));
        $this->assertSame(2, $container->getDefinition('http_client.retry_strategy')->getArgument(2));
        $this->assertSame(0, $container->getDefinition('http_client.retry_strategy')->getArgument(3));
        $this->assertSame(0.3, $container->getDefinition('http_client.retry_strategy')->getArgument(4));
        $this->assertSame(2, $container->getDefinition('http_client.retryable')->getArgument(2));

        $this->assertSame(RetryableHttpClient::class, $container->getDefinition('foo.retryable')->getClass());
        $this->assertSame(4, $container->getDefinition('foo.retry_strategy')->getArgument(2));
    }

    public function testHttpClientWithQueryParameterKey()
    {
        $container = $this->createContainerFromFile('http_client_xml_key');

        $expected = [
            'key' => 'foo',
        ];
        $this->assertSame($expected, $container->getDefinition('foo.scoping')->getArgument(2)['query']);

        $expected = [
            'host' => '127.0.0.1',
        ];
        $this->assertSame($expected, $container->getDefinition('foo.scoping')->getArgument(2)['resolve']);
    }

    public function testHttpClientFullDefaultOptions()
    {
        $container = $this->createContainerFromFile('http_client_full_default_options');

        $defaultOptions = $container->getDefinition('http_client.transport')->getArgument(0);

        $this->assertSame(['X-powered' => 'PHP'], $defaultOptions['headers']);
        $this->assertSame(2, $defaultOptions['max_redirects']);
        $this->assertSame(2.0, (float) $defaultOptions['http_version']);
        $this->assertSame(['localhost' => '127.0.0.1'], $defaultOptions['resolve']);
        $this->assertSame('proxy.org', $defaultOptions['proxy']);
        $this->assertSame(3.5, $defaultOptions['timeout']);
        $this->assertSame(10.1, $defaultOptions['max_duration']);
        $this->assertSame(1.5, $defaultOptions['max_connect_duration']);
        $this->assertSame('127.0.0.1', $defaultOptions['bindto']);
        $this->assertTrue($defaultOptions['verify_peer']);
        $this->assertTrue($defaultOptions['verify_host']);
        $this->assertSame('/etc/ssl/cafile', $defaultOptions['cafile']);
        $this->assertSame('/etc/ssl', $defaultOptions['capath']);
        $this->assertSame('/etc/ssl/cert.pem', $defaultOptions['local_cert']);
        $this->assertSame('/etc/ssl/private_key.pem', $defaultOptions['local_pk']);
        $this->assertSame('password123456', $defaultOptions['passphrase']);
        $this->assertSame('RC4-SHA:TLS13-AES-128-GCM-SHA256', $defaultOptions['ciphers']);
        $this->assertSame([
            'pin-sha256' => ['14s5erg62v1v8471g2revg48r7==', 'jsda84hjtyd4821bgfesd215bsfg5412='],
            'md5' => 'sdhtb481248721thbr=',
        ], $defaultOptions['peer_fingerprint']);
        $this->assertSame(['foo' => ['bar' => 'baz']], $defaultOptions['extra']);
    }

    public function testHttpClientRateLimiter()
    {
        if (!class_exists(ThrottlingHttpClient::class)) {
            $this->expectException(LogicException::class);
        }

        $container = $this->createContainerFromFile('http_client_rate_limiter');

        $this->assertTrue($container->hasDefinition('http_client.throttling'));
        $definition = $container->getDefinition('http_client.throttling');
        $this->assertSame(ThrottlingHttpClient::class, $definition->getClass());
        $this->assertSame('http_client', $definition->getDecoratedService()[0]);
        $this->assertCount(2, $arguments = $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('.inner', (string) $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('http_client.throttling.limiter', (string) $arguments[1]);

        $this->assertTrue($container->hasDefinition('foo.throttling'));
        $definition = $container->getDefinition('foo.throttling');
        $this->assertSame(ThrottlingHttpClient::class, $definition->getClass());
        $this->assertSame('foo', $definition->getDecoratedService()[0]);
        $this->assertCount(2, $arguments = $definition->getArguments());
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('.inner', (string) $arguments[0]);
        $this->assertInstanceOf(Reference::class, $arguments[1]);
        $this->assertSame('foo.throttling.limiter', (string) $arguments[1]);
    }

    public function testRateLimiterAttributeListener()
    {
        $container = $this->createContainerFromFile('http_client_rate_limiter');

        $this->assertTrue($container->hasDefinition('rate_limiter.attribute_listener'));
        $definition = $container->getDefinition('rate_limiter.attribute_listener');
        $this->assertSame(RateLimitAttributeListener::class, $definition->getClass());
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));
    }

    public function testRateLimitValueResolver()
    {
        $container = $this->createContainerFromFile('http_client_rate_limiter');

        $definition = $container->getDefinition('argument_resolver.rate_limit');
        $this->assertSame(RateLimitValueResolver::class, $definition->getClass());
        $this->assertSame([['priority' => 100, 'name' => RateLimitValueResolver::class]], $definition->getTag('controller.argument_value_resolver'));
        $this->assertTrue($definition->hasTag('kernel.event_subscriber'));
    }

    public function testRateLimiterAttributeListenerIsRemovedWhenRateLimiterIsDisabled()
    {
        $container = $this->createContainerFromFile('rate_limiter_disabled');

        $this->assertFalse($container->hasDefinition('rate_limiter.attribute_listener'));
        $this->assertFalse($container->hasDefinition('argument_resolver.rate_limit'));
    }

    public function testControllerExpressionLanguageRegistersTheSecurityProvider()
    {
        $container = $this->createContainerFromFile('full');

        $this->assertEquals(
            [['registerProvider', [new Reference('security.expression_language_provider', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]]],
            $container->getDefinition('controller.expression_language')->getMethodCalls(),
        );
    }

    /**
     * @param array{profiler?: bool|array<string, mixed>, test?: bool} $extraConfig
     */
    #[DataProvider('provideLoggerListenerRegistration')]
    public function testLoggerListenerRegistration(string $serviceId, array $extraConfig, bool $expectedRegistered, bool $expectedGated)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) use ($extraConfig) {
            $container->loadFromExtension('framework', array_merge([
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'secret' => 's3cr3t',
                'mailer' => ['dsn' => 'smtp://null'],
            ], $extraConfig));
        });

        $this->assertSame($expectedRegistered, $container->hasDefinition($serviceId));

        if (!$expectedRegistered) {
            return;
        }

        $arguments = $container->getDefinition($serviceId)->getArguments();

        if ($expectedGated) {
            $this->assertEquals(new Reference('profiler.is_disabled_state_checker', ContainerInterface::NULL_ON_INVALID_REFERENCE), $arguments[0]);
        } else {
            $this->assertSame([], $arguments);
        }
    }

    public static function provideLoggerListenerRegistration(): iterable
    {
        $profiler = ['profiler' => ['enabled' => true]];
        $serviceId = 'mailer.message_logger_listener';

        // Nothing consumes the retained messages, so the listener is dropped.
        yield 'neither profiler nor test' => [$serviceId, [], false, false];

        // The profiler consumes them, but only while it is collecting.
        yield 'profiler only' => [$serviceId, $profiler, true, true];

        // The assertions read the listener directly, so it must always collect.
        yield 'test only' => [$serviceId, ['test' => true], true, false];
        yield 'profiler and test' => [$serviceId, $profiler + ['test' => true], true, false];
    }

    public function testHttpClientNoMock()
    {
        $container = $this->createContainerFromFile('http_client_scoped_without_query_option');

        $definition = $container->getDefinition('foo');
        $arguments = $definition->getArgument(0);

        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('http_client.transport', (string) $arguments[0]);
    }

    public function testHttpClientMockResponseFactory()
    {
        $container = $this->createContainerFromFile('http_client_mock_response_factory');

        $this->assertTrue($container->hasDefinition('.http_client.mock_transport.my_factory'));
        $this->assertTrue($container->hasDefinition('.http_client.mock_transport.my_other_factory'));

        // opted-out clients point at the undecorated real transport, renamed by the mock decoration
        $definition = $container->getDefinition('notMocked');
        $arguments = $definition->getArgument(0);
        $this->assertSame('http_client.transport.real', (string) $arguments[0]);

        // "mocked" inherits the top-level factory, which decorates "http_client.transport" in place
        $definition = $container->getDefinition('mocked');
        $arguments = $definition->getArgument(0);
        $this->assertSame('http_client.transport', (string) $arguments[0]);

        $definition = $container->getDefinition('mocked_custom_factory');
        $arguments = $definition->getArgument(0);
        $this->assertSame('.http_client.mock_transport.my_other_factory', (string) $arguments[0]);
    }

    public function testHttpClientUseMockClientButOverrideInScopedClientsAndEnableFactories()
    {
        $container = $this->createContainerFromFile('http_client_mock');

        $this->assertTrue($container->hasDefinition('http_client.mock_transport'));
        $this->assertTrue($container->hasDefinition('.http_client.mock_transport.my_response_factory'));

        // opted-out clients point at the undecorated real transport, renamed by the mock decoration
        $definition = $container->getDefinition('notMocked');
        $arguments = $definition->getArgument(0);
        $this->assertSame('http_client.transport.real', (string) $arguments[0]);

        // "mocked" inherits the top-level boolean factory, which decorates "http_client.transport" in place
        $definition = $container->getDefinition('mocked');
        $arguments = $definition->getArgument(0);
        $this->assertSame('http_client.transport', (string) $arguments[0]);

        $definition = $container->getDefinition('mocked_with_factory');
        $arguments = $definition->getArgument(0);
        $this->assertSame('.http_client.mock_transport.my_response_factory', (string) $arguments[0]);
    }

    public function testHttpClientRootClientMockedFromTopLevelFactory()
    {
        $container = $this->createContainerFromFile('http_client_mock_response_factory');

        // The root client keeps using "http_client.transport"; the mock decorates it in place so decorators
        // registered on "http_client.transport" are preserved.
        $definition = $container->getDefinition('http_client');
        $arguments = $definition->getArgument(0);
        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('http_client.transport', (string) $arguments[0]);

        $decoratedService = $container->getDefinition('.http_client.mock_transport.my_factory')->getDecoratedService();
        $this->assertSame('http_client.transport', $decoratedService[0]);
        $this->assertSame('http_client.transport.real', $decoratedService[1]);
        $this->assertSame(\PHP_INT_MAX, $decoratedService[2]);
    }

    public function testHttpClientRootClientMockedFromBooleanTopLevel()
    {
        $container = $this->createContainerFromFile('http_client_mock');

        $definition = $container->getDefinition('http_client');
        $arguments = $definition->getArgument(0);
        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('http_client.transport', (string) $arguments[0]);

        $decoratedService = $container->getDefinition('http_client.mock_transport')->getDecoratedService();
        $this->assertSame('http_client.transport', $decoratedService[0]);
        $this->assertSame('http_client.transport.real', $decoratedService[1]);
        $this->assertSame(\PHP_INT_MAX, $decoratedService[2]);
    }

    /**
     * Configuring a mock response factory must decorate "http_client.transport" in place, not replace it as the
     * transport referenced by "http_client". Otherwise any decorator registered on "http_client.transport" (a
     * common way to add cross-cutting behavior, e.g. dispatching an event per request) is silently removed from
     * the chain as soon as a mock factory is configured.
     */
    public function testHttpClientMockResponseFactoryKeepsTransportDecoratable()
    {
        $container = $this->createContainerFromFile('http_client_mock_response_factory');

        // "http_client" keeps using "http_client.transport", so decorators registered on it stay in the chain.
        $this->assertSame('http_client.transport', (string) $container->getDefinition('http_client')->getArgument(0)[0]);

        // The mock is wired as the innermost decorator of "http_client.transport", not as its replacement, so
        // decorators registered with any priority keep wrapping it.
        $decoratedService = $container->getDefinition('.http_client.mock_transport.my_factory')->getDecoratedService();
        $this->assertNotNull($decoratedService, 'The mock transport must decorate "http_client.transport".');
        $this->assertSame('http_client.transport', $decoratedService[0]);
        $this->assertSame(\PHP_INT_MAX, $decoratedService[2]);
    }

    public function testHttpClientRootClientNotMockedByDefault()
    {
        $container = $this->createContainerFromFile('http_client_scoped_without_query_option');

        $definition = $container->getDefinition('http_client');
        $arguments = $definition->getArgument(0);
        $this->assertCount(1, $arguments);
        $this->assertInstanceOf(Reference::class, $arguments[0]);
        $this->assertSame('http_client.transport', (string) $arguments[0]);
    }

    public function testRegisterParameterCollectingBehaviorDescribingTags()
    {
        try {
            $defaultTags = (new \ReflectionClassConstant(AddBehaviorDescribingTagsPass::class, 'DEFAULT_TAGS'))->getValue();
        } catch (\ReflectionException) {
            $defaultTags = [];
        }

        if (!\in_array('proxy', $defaultTags, true)) {
            $this->markTestSkipped('Requires symfony/dependency-injection registering "proxy" and "container.service_subscriber.locator" as default behavior-describing tags.');
        }

        $container = $this->createContainerFromFile('default_config', [], true, false);
        $container->addCompilerPass(new AddBehaviorDescribingTagsPass([
            'container.do_not_inline',
            'container.service_locator',
            'container.service_subscriber',
            'kernel.event_subscriber',
            'kernel.event_listener',
            'kernel.reset',
        ]));
        $container->addCompilerPass(new AddBehaviorDescribingTagsPass(['kernel.locale_aware']));
        $container->compile();

        $this->assertTrue($container->hasParameter('container.behavior_describing_tags'));
        $this->assertEquals([
            ...$defaultTags,
            'kernel.event_subscriber',
            'kernel.event_listener',
            'kernel.reset',
            'kernel.locale_aware',
        ], $container->getParameter('container.behavior_describing_tags'));
    }

    public function testTrustedProxiesWithPrivateRanges()
    {
        $container = $this->createContainerFromFile('trusted_proxies_private_ranges');

        $this->assertSame(IpUtils::PRIVATE_RANGES, $container->getParameter('kernel.trusted_proxies'));
    }

    public function testAssetMapperWithoutAssets()
    {
        $container = $this->createContainerFromFile('asset_mapper_without_assets');

        $this->assertTrue($container->has('asset_mapper'));
        $this->assertSame([['method' => 'reset', 'on_invalid' => 'ignore']], $container->getDefinition('asset_mapper.cached_mapped_asset_factory')->getTag('kernel.reset'));
        $this->assertFalse($container->has('asset_mapper.asset_package'));
        $this->assertFalse($container->has('assets.packages'));
        $this->assertFalse($container->has('assets._default_package'));
    }

    #[TestWith([true, '/assets_path/'])]
    #[TestWith([false, null])]
    public function testAssetMapperDevServerPrefix(bool $server, ?string $expectedPrefix)
    {
        $container = $this->createContainerFromClosure(static function ($container) use ($server) {
            $container->registerExtension(new AssetBundle()->getContainerExtension());
            $container->loadFromExtension('framework', [
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'assets' => null,
                'asset_mapper' => [
                    'server' => $server,
                    'public_prefix' => '/assets_path/',
                    'metadata_dir' => '%kernel.share_dir%/assets',
                    'paths' => ['assets/'],
                ],
            ]);
        });

        $this->assertSame($expectedPrefix, $container->getDefinition('asset_mapper.asset_package')->getArgument(3));
    }

    public function testAssetMapperMinimumReleaseAge()
    {
        $container = $this->createContainerFromFile('asset_mapper_minimum_release_age');

        $this->assertSame(604800, $container->getDefinition('asset_mapper.importmap.update_checker')->getArgument(3));
    }

    public function testAssetMapperImportmapEntries()
    {
        $container = $this->createContainerFromClosure(static function ($container) {
            $container->registerExtension(new AssetBundle()->getContainerExtension());
            $container->loadFromExtension('framework', [
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'assets' => null,
                'asset_mapper' => [
                    'paths' => ['assets/'],
                    'metadata_dir' => '%kernel.share_dir%/assets',
                    'importmap_entries' => 'reachable',
                    'importmap_polyfill' => 'my-polyfill',
                ],
            ]);
        });

        $definition = $container->getDefinition('asset_mapper.importmap.generator');
        $this->assertSame('reachable', $definition->getArgument(4));
        // the polyfill name is configured on the renderer only, and handed over at render time
        $this->assertSame('my-polyfill', $container->getDefinition('asset_mapper.importmap.renderer')->getArgument(3));
    }

    public function testAssetMapperMetadataDirIsConfigurable()
    {
        $container = $this->createContainerFromFile('asset_mapper_metadata_dir');

        $this->assertSame(
            $container->getParameter('kernel.project_dir').'/var/assets',
            $container->getDefinition('asset_mapper.compiled_asset_mapper_config_reader')->getArgument(0),
        );
    }

    public function testAssetMapperMetadataDirFallsBackToThePublicAssetsDirectory()
    {
        $container = $this->createContainerFromFile('asset_mapper_default_metadata_dir');

        $this->assertStringEndsWith(
            '/assets',
            $container->getDefinition('asset_mapper.compiled_asset_mapper_config_reader')->getArgument(0),
        );
    }

    public function testJsonStreamerConfigurationIsForwardedToJsonStreamerBundle()
    {
        $container = $this->createContainerFromFile('legacy_json_streamer');

        $this->assertTrue($container->has('test_json_streamer_stream_writer'));
        $this->assertSame(['include_null_properties' => true], $container->getParameter('.json_streamer.default_options'));
    }

    public function testSecretsDecryptionEnvVarWithDot()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'secrets' => [
                    'enabled' => true,
                    'vault_directory' => '%kernel.project_dir%/config/secrets/%kernel.environment%',
                    'decryption_env_var' => 'dynamic.var',
                ],
            ]);
        });
        $this->assertTrue($container->hasDefinition('secrets.vault'));
    }

    public function testSecretsAlgorithm()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'secrets' => [
                    'algorithm' => 'xwing',
                ],
            ]);
        });

        $this->assertSame('xwing', $container->getDefinition('secrets.vault')->getArgument(3));

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'secrets' => true,
            ]);
        });

        $this->assertSame('x25519', $container->getDefinition('secrets.vault')->getArgument(3));
    }

    public function testSecretsDecryptionEnvVarWithInvalidCharacters()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value "invalid@var" set as "decryption_env_var": only "word" and dot characters are allowed.');
        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('framework', [
                'secrets' => [
                    'enabled' => true,
                    'vault_directory' => '%kernel.project_dir%/config/secrets/%kernel.environment%',
                    'decryption_env_var' => 'invalid@var',
                ],
            ]);
        });
    }

    public function testYamlLintCommandUsesTheKernelConfigDir()
    {
        if (!interface_exists(SchemaResolverInterface::class)) {
            $this->markTestSkipped('The installed symfony/yaml has no JSON schema support.');
        }

        $container = $this->createContainerFromFile('default_config', ['.kernel.config_dir' => '/project/config']);

        $resolver = $container->getDefinition('console.command.yaml_lint')->getArgument(0);

        $this->assertSame('/project/config', $resolver->getArgument(0));
    }

    public function testYamlLintCommandWithoutKernelConfigDir()
    {
        if (!interface_exists(SchemaResolverInterface::class)) {
            $this->markTestSkipped('The installed symfony/yaml has no JSON schema support.');
        }

        $container = $this->createContainerFromFile('default_config');

        $resolver = $container->getDefinition('console.command.yaml_lint')->getArgument(0);

        // Without a config directory, the generated schema.json is never applied.
        $this->assertNull($resolver->getArgument(0));
    }

    public function testNamesWithDashes()
    {
        $container = $this->createContainerFromFile('names_with_dashes', [], true, true, null, [new WorkflowBundle()->getContainerExtension(), new HtmlSanitizerBundle()->getContainerExtension()]);

        $this->assertCachePoolServiceDefinitionIsCreated($container, 'cache.my-pool', 'cache.adapter.array', 30);
        $this->assertSame('my-limiter', $container->getDefinition('limiter.my-limiter')->getArgument(0)['id']);
        $this->assertSame(['allowSafeElements', [], true], $container->getDefinition('html_sanitizer.config.my-sanitizer')->getMethodCalls()[0]);
        $this->assertSame(['draft', 'in-review'], $container->getDefinition('workflow.my-workflow.definition')->getArgument(0));
        $this->assertSame('to-review', $container->getDefinition('.workflow.my-workflow.transition.0')->getArgument(0));
    }

    protected function createContainer(array $data = [])
    {
        $tmpDir = sys_get_temp_dir().'/sf_framework-bundle_'.hash('xxh32', __FILE__);

        $container = new ContainerBuilder(new EnvPlaceholderParameterBag(array_merge([
            'kernel.bundles' => ['FrameworkBundle' => FrameworkBundle::class],
            'kernel.bundles_metadata' => ['FrameworkBundle' => ['namespace' => 'Symfony\\Bundle\\FrameworkBundle', 'path' => __DIR__.'/../..']],
            'kernel.cache_dir' => $tmpDir,
            'kernel.build_dir' => $tmpDir,
            'kernel.share_dir' => $tmpDir,
            'kernel.project_dir' => __DIR__,
            'kernel.debug' => false,
            'kernel.environment' => 'test',
            'kernel.runtime_mode.web' => true,
            'kernel.name' => 'kernel',
            'kernel.container_class' => 'testContainer',
            'container.build_hash' => 'Abc1234',
            'container.build_id' => hash('crc32', 'Abc123423456789'),
            'container.build_time' => 23456789,
        ], $data)));

        new ServicesBundle()->getContainerExtension()->load([], $container);
        $cacheBundle = new CacheBundle();
        $cacheBundle->build($container);
        $container->registerExtension($cacheBundle->getContainerExtension());
        $container->registerExtension(new LockBundle()->getContainerExtension());
        $container->registerExtension(new MessengerBundle()->getContainerExtension());
        $container->registerExtension(new SchedulerBundle()->getContainerExtension());
        $container->registerExtension(new JsonStreamerBundle()->getContainerExtension());
        $container->registerExtension(new PropertyInfoBundle()->getContainerExtension());
        $container->registerExtension(new AssetMapperBundle()->getContainerExtension());
        $container->registerExtension(new RateLimiterBundle()->getContainerExtension());
        $container->registerExtension(new WebhookBundle()->getContainerExtension());
        $container->registerExtension(new HttpClientBundle()->getContainerExtension());
        $container->registerExtension(new MailerBundle()->getContainerExtension());
        $container->getCompilerPassConfig()->setMergePass(new MergeExtensionConfigurationPass(['cache']));

        return $container;
    }

    /**
     * @param list<ExtensionInterface> $extraExtensions extensions a forwarded configuration key needs
     */
    protected function createContainerFromFile(string $file, array $data = [], bool $resetCompilerPasses = true, bool $compile = true, ?FrameworkExtension $extension = null, array $extraExtensions = []): ContainerBuilder
    {
        $cacheKey = md5(static::class.$file.serialize($data).serialize(\array_map(\get_class(...), $extraExtensions)));
        if ($compile && isset(self::$containerCache[$cacheKey])) {
            return self::$containerCache[$cacheKey];
        }
        $container = $this->createContainer($data);
        $container->registerExtension($extension ?: new FrameworkExtension());

        foreach ($extraExtensions as $extraExtension) {
            $container->registerExtension($extraExtension);
        }

        $this->loadFromFile($container, $file);

        if ($resetCompilerPasses) {
            $container->getCompilerPassConfig()->setOptimizationPasses([]);
            $container->getCompilerPassConfig()->setRemovingPasses([]);
            $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        }
        $container->getCompilerPassConfig()->setBeforeOptimizationPasses([new AddBehaviorDescribingTagsPass(), new LoggerPass(), ...self::bundlePasses()]);
        $container->getCompilerPassConfig()->setBeforeRemovingPasses([new AddConstraintValidatorsPass(), new TranslatorPass()]);

        if (!$compile) {
            return $container;
        }
        $container->compile();

        return self::$containerCache[$cacheKey] = $container;
    }

    /**
     * The passes each bundle registers in build(), which a container built from FrameworkExtension alone misses.
     *
     * @return list<CompilerPassInterface>
     */
    protected static function bundlePasses(): array
    {
        return [
            new ContainerRemoveMissingDependenciesPass(),
            new DefaultLockFactoryPass(),
            new DefaultMessageBusPass(),
            new RemoveMissingDependenciesPass(),
            new AssetMapperRemoveMissingDependenciesPass(),
            new WebhookRemoveMissingDependenciesPass(),
            new MailerRemoveMissingDependenciesPass(),
            new NotifierRemoveMissingDependenciesPass(),
            new ValidatorRemoveMissingDependenciesPass(),
            new TranslatorRemoveMissingDependenciesPass(),
            new ReportMissingDependenciesPass(),
        ];
    }

    protected function createContainerFromClosure($closure, $data = [], bool $compile = true): ContainerBuilder
    {
        $container = $this->createContainer($data);
        $container->registerExtension(new FrameworkExtension());
        $loader = new ClosureLoader($container);
        $loader->load($closure);

        foreach (self::bundlePasses() as $pass) {
            $container->addCompilerPass($pass);
        }
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);

        if ($compile) {
            $container->compile();
        }

        return $container;
    }

    private function assertCachePoolServiceDefinitionIsCreated(ContainerBuilder $container, $id, $adapter, $defaultLifetime)
    {
        $this->assertTrue($container->has($id), \sprintf('Service definition "%s" for cache pool of type "%s" is registered', $id, $adapter));

        $poolDefinition = $container->getDefinition($id);

        $this->assertInstanceOf(ChildDefinition::class, $poolDefinition, \sprintf('Cache pool "%s" is based on an abstract cache pool.', $id));

        $this->assertTrue($poolDefinition->hasTag('cache.pool'), \sprintf('Service definition "%s" is tagged with the "cache.pool" tag.', $id));
        $this->assertFalse($poolDefinition->isAbstract(), \sprintf('Service definition "%s" is not abstract.', $id));

        $tag = $poolDefinition->getTag('cache.pool');
        $this->assertArrayHasKey('default_lifetime', $tag[0], 'The default lifetime is stored as an attribute of the "cache.pool" tag.');
        $this->assertSame($defaultLifetime, $tag[0]['default_lifetime'], 'The default lifetime is stored as an attribute of the "cache.pool" tag.');

        $parentDefinition = $poolDefinition;
        do {
            $parentId = $parentDefinition->getParent();
            $parentDefinition = $container->findDefinition($parentId);
        } while ($parentDefinition instanceof ChildDefinition);

        match ($adapter) {
            'cache.adapter.apcu' => $this->assertSame(ApcuAdapter::class, $parentDefinition->getClass()),
            'cache.app', 'cache.adapter.filesystem' => $this->assertSame(FilesystemAdapter::class, $parentDefinition->getClass()),
            'cache.adapter.psr6' => $this->assertSame(ProxyAdapter::class, $parentDefinition->getClass()),
            'cache.adapter.redis' => $this->assertSame(RedisAdapter::class, $parentDefinition->getClass()),
            'cache.adapter.array' => $this->assertSame(ArrayAdapter::class, $parentDefinition->getClass()),
            default => $this->fail('Unresolved adapter: '.$adapter),
        };
    }
}
