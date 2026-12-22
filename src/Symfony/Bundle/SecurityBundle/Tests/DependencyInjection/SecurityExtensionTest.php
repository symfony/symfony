<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\PhpUnit\ExpectDeprecationTrait;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\FirewallListenerFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\SecurityFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Fixtures\UserProvider\DummyProvider;
use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\FirewallEntryPointBundle\Security\EntryPointStub;
use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\GuardedBundle\AppCustomAuthenticator;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUserChecker;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\HttpBasicAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\PassportInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\RememberMe\AbstractRememberMeHandler;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

class SecurityExtensionTest extends TestCase
{
    use ExpectDeprecationTrait;

    public function testInvalidCheckPath()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The check_path "/some_area/login_check" for login method "form_login" is not matched by the firewall pattern "/secured_area/.*".');
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/secured_area/.*',
                    'form_login' => [
                        'check_path' => '/some_area/login_check',
                    ],
                ],
            ],
        ]);

        $container->compile();
    }

    /**
     * @group legacy
     */
    public function testFirewallWithoutAuthenticationListener()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('No authentication listener registered for firewall "some_firewall"');
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                ],
            ],
        ]);

        $container->compile();
    }

    public function testFirewallWithInvalidUserProvider()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unable to create definition for "security.user.provider.concrete.my_foo" user provider');
        $container = $this->getRawContainer();

        $extension = $container->getExtension('security');
        $extension->addUserProviderFactory(new DummyProvider());

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'my_foo' => ['foo' => []],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
        ]);

        $container->compile();
    }

    public function testDisableRoleHierarchyVoter()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'role_hierarchy' => null,

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => null,
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.access.role_hierarchy_voter'));
    }

    /**
     * @group legacy
     */
    public function testGuardHandlerIsPassedStatelessFirewalls()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '^/admin',
                    'http_basic' => null,
                ],
                'stateless_firewall' => [
                    'pattern' => '/.*',
                    'stateless' => true,
                    'http_basic' => null,
                ],
            ],
        ]);

        $container->compile();
        $definition = $container->getDefinition('security.authentication.guard_handler');
        $this->assertSame(['stateless_firewall'], $definition->getArgument(2));
    }

    /**
     * @group legacy
     */
    public function testRememberMeUsesTheFirewallSessionStrategy()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => ['pattern' => '^/', 'form_login' => null, 'remember_me' => []],
                'api' => ['pattern' => '^/', 'stateless' => true, 'form_login' => null, 'remember_me' => []],
            ],
        ]);

        $container->compile();

        $this->assertSame('security.authentication.session_strategy.main', (string) $container->getDefinition('security.authentication.listener.rememberme.main')->getArgument(6));
        $this->assertSame('security.authentication.session_strategy.api', (string) $container->getDefinition('security.authentication.listener.rememberme.api')->getArgument(6));
        $this->assertSame('security.authentication.session_strategy_noop', (string) $container->getAlias('security.authentication.session_strategy.api'));
    }

    /**
     * @group legacy
     *
     * @testWith [true]
     *           [false]
     */
    public function testGuardHandlerIsPassedTheUserCheckersOfTheFirewalls(bool $authenticatorManagerEnabled)
    {
        $container = $this->getRawContainer();
        $container->register('app.user_checker', TestUserChecker::class);

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => $authenticatorManagerEnabled,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'no_security' => [
                    'pattern' => '^/public',
                    'security' => false,
                ],
                'some_firewall' => [
                    'pattern' => '^/admin',
                    'http_basic' => null,
                    'user_checker' => 'app.user_checker',
                ],
                'stateless_firewall' => [
                    'pattern' => '/.*',
                    'stateless' => true,
                    'http_basic' => null,
                ],
            ],
        ]);

        $container->compile();

        $locator = $container->getDefinition('security.authentication.guard_handler')->getArgument(3);
        $userCheckers = $container->getDefinition((string) $locator)->getArgument(0);

        $this->assertSame(['some_firewall', 'stateless_firewall'], array_keys($userCheckers));
        $this->assertSame(TestUserChecker::class, $container->findDefinition((string) $userCheckers['some_firewall']->getValues()[0])->getClass());
        $this->assertSame(InMemoryUserChecker::class, $container->findDefinition((string) $userCheckers['stateless_firewall']->getValues()[0])->getClass());
    }

    public function testSwitchUserNotStatelessOnStatelessFirewall()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'stateless' => true,
                    'http_basic' => null,
                    'switch_user' => true,
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->getDefinition('security.authentication.switchuser_listener.some_firewall')->getArgument(9));
    }

    public function testPerListenerProvider()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],

            'firewalls' => [
                'default' => [
                    'http_basic' => ['provider' => 'second'],
                ],
            ],
        ]);

        $container->compile();
        $this->addToAssertionCount(1);
    }

    public function testMissingProviderForListener()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Not configuring explicitly the provider for the "http_basic" authenticator on "ambiguous" firewall is ambiguous as there is more than one registered provider.');
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],

            'firewalls' => [
                'ambiguous' => [
                    'http_basic' => true,
                    'form_login' => ['provider' => 'second'],
                ],
            ],
        ]);

        $container->compile();
    }

    public function testPerListenerProviderWithRememberMeAndAnonymous()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],

            'firewalls' => [
                'default' => [
                    'form_login' => ['provider' => 'second'],
                    'remember_me' => ['secret' => 'baz'],
                ],
            ],
        ]);

        $container->compile();
        $this->addToAssertionCount(1);
    }

    public function testRememberMeTokenVerifierUsesTheAppCache()
    {
        $container = $this->getRawContainer();
        $container->register('cache.app', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => ['form_login' => null, 'remember_me' => ['secret' => 'baz']],
            ],
        ]);

        $container->compile();

        $this->assertSame(\stdClass::class, $container->getDefinition('cache.security_token_verifier')->getClass());
    }

    /**
     * @dataProvider provideRememberMeProviderConfigs
     */
    public function testRememberMeUsesTheProviderOfTheAuthenticatorsThatSupportIt(array $firewall, string $expectedProvider)
    {
        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],
            'firewalls' => [
                'main' => $firewall + ['remember_me' => ['secret' => 'baz']],
            ],
        ]);

        $container->compile();

        $this->assertEquals(new Reference($expectedProvider), $container->getDefinition('security.authenticator.remember_me_handler.main')->getArgument(1));
    }

    public static function provideRememberMeProviderConfigs(): iterable
    {
        $first = 'foo';
        $second = 'bar';

        yield 'provider of the firewall' => [['provider' => 'first', 'form_login' => null], $first];
        yield 'provider of the authenticator' => [['provider' => 'first', 'form_login' => ['provider' => 'second']], $second];
        yield 'provider of the authenticator, with login throttling' => [['provider' => 'first', 'form_login' => ['provider' => 'second'], 'login_throttling' => ['limiter' => 'app.limiter']], $second];
        yield 'another provider for http_basic' => [['entry_point' => 'form_login', 'form_login' => ['provider' => 'second'], 'http_basic' => ['provider' => 'first']], $second];
        yield 'another provider for x509' => [['entry_point' => 'form_login', 'form_login' => ['provider' => 'second'], 'x509' => ['provider' => 'first']], $second];
        yield 'another provider for remote_user' => [['entry_point' => 'form_login', 'form_login' => ['provider' => 'second'], 'remote_user' => ['provider' => 'first']], $second];
        yield 'custom authenticator' => [['provider' => 'second', 'custom_authenticators' => [TestAuthenticator::class]], $second];
        yield 'custom authenticator and form_login' => [['provider' => 'second', 'entry_point' => 'form_login', 'form_login' => null, 'custom_authenticators' => [TestAuthenticator::class]], $second];
        yield 'no authenticator that supports remember-me' => [['provider' => 'second', 'http_basic' => ['provider' => 'first']], $second];
        yield 'user_providers option' => [['form_login' => ['provider' => 'first'], 'remember_me' => ['secret' => 'baz', 'user_providers' => ['second']]], $first];
    }

    /**
     * @group legacy
     */
    public function testRememberMeUsesAllProvidersForCustomAuthenticatorsWithoutProvider()
    {
        $this->expectDeprecation('Since symfony/security-bundle 5.4: Not configuring explicitly the provider for the "main" firewall is deprecated because it\'s ambiguous as there is more than one registered provider. Set the "provider" key to one of the configured providers, even if your custom authenticators don\'t use it.');

        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],
            'firewalls' => [
                'main' => [
                    'custom_authenticators' => [TestAuthenticator::class],
                    'remember_me' => ['secret' => 'baz'],
                ],
            ],
        ]);

        $container->compile();

        $this->assertEquals(new Reference('security.user_providers'), $container->getDefinition('security.authenticator.remember_me_handler.main')->getArgument(1));
    }

    /**
     * @dataProvider provideRememberMeConfigsWithDifferentProviders
     */
    public function testRememberMeRejectsDifferentProvidersForTheAuthenticatorsThatSupportIt(array $firewall, string $expectedMessage)
    {
        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],
            'firewalls' => [
                'main' => $firewall + ['remember_me' => ['secret' => 'baz']],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $container->compile();
    }

    public static function provideRememberMeConfigsWithDifferentProviders(): iterable
    {
        $loginLink = ['check_route' => 'login_check', 'signature_properties' => ['id']];

        yield 'form_login and login_link' => [
            ['entry_point' => 'form_login', 'form_login' => ['provider' => 'first'], 'login_link' => $loginLink + ['provider' => 'second']],
            'Remember-me on firewall "main" needs the "login_link", "form_login" authenticators to use the same user provider.',
        ];
        yield 'form_login and the provider of the firewall for login_link' => [
            ['provider' => 'second', 'entry_point' => 'form_login', 'form_login' => ['provider' => 'first'], 'login_link' => $loginLink],
            'Remember-me on firewall "main" needs the "login_link", "form_login" authenticators to use the same user provider.',
        ];
        yield 'form_login and the provider of the firewall for custom authenticators' => [
            ['provider' => 'second', 'entry_point' => 'form_login', 'form_login' => ['provider' => 'first'], 'custom_authenticators' => [TestAuthenticator::class]],
            'Remember-me on firewall "main" needs the "custom_authenticators", "form_login" authenticators to use the same user provider.',
        ];
    }

    public function testRegisterRequestMatchersWithAllowIfExpression()
    {
        $container = $this->getRawContainer();

        $rawExpression = "'foo' == 'bar' or 1 in [1, 3, 3]";

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
            'access_control' => [
                ['path' => '/', 'allow_if' => $rawExpression],
            ],
        ]);

        $container->compile();
        $accessMap = $container->getDefinition('security.access_map');
        $this->assertCount(1, $accessMap->getMethodCalls());
        $call = $accessMap->getMethodCalls()[0];
        $this->assertSame('add', $call[0]);
        $args = $call[1];
        $this->assertCount(3, $args);
        $expressionId = $args[1][0];
        $this->assertTrue($container->hasDefinition($expressionId));
        $expressionDef = $container->getDefinition($expressionId);
        $this->assertSame(Expression::class, $expressionDef->getClass());
        $this->assertSame($rawExpression, $expressionDef->getArgument(0));

        $this->assertTrue($container->hasDefinition('security.cache_warmer.expression'));
        $this->assertEquals(
            new IteratorArgument([new Reference($expressionId)]),
            $container->getDefinition('security.cache_warmer.expression')->getArgument(0)
        );
    }

    /**
     * @dataProvider provideFalsyAllowIf
     */
    public function testFalsyAllowIfIsKeptAsAnExpression($allowIf, string $expectedExpression)
    {
        $container = $this->getRawContainer();
        $container->setParameter('closed', false);

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
            'access_control' => [
                ['path' => '/', 'allow_if' => $allowIf],
            ],
        ]);

        $container->compile();
        $args = $container->getDefinition('security.access_map')->getMethodCalls()[0][1];
        $this->assertCount(1, $args[1]);
        $this->assertSame($expectedExpression, $container->getDefinition((string) $args[1][0])->getArgument(0));
    }

    public static function provideFalsyAllowIf(): iterable
    {
        yield 'false' => [false, 'false'];
        yield 'true' => [true, 'true'];
        yield 'int 0' => [0, '0'];
        yield 'string 0' => ['0', '0'];
        yield 'parameter' => ['%closed%', 'false'];
    }

    public function testAccessControlRuleRestrictedToGetAppliesToHeadRequests()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'main' => ['pattern' => '^/', 'http_basic' => []],
            ],
            'access_control' => [
                ['path' => '^/admin', 'roles' => 'ROLE_ADMIN', 'methods' => ['GET']],
                ['path' => '^/upload', 'roles' => 'ROLE_USER', 'methods' => ['POST']],
            ],
        ]);
        $container->compile();

        [$adminRule, $uploadRule] = $container->getDefinition('security.access_map')->getMethodCalls();

        $matcher = $this->createRequestMatcher($container, $adminRule[1][0]);
        $this->assertTrue($matcher->matches(Request::create('/admin', 'GET')));
        $this->assertTrue($matcher->matches(Request::create('/admin', 'HEAD')));

        $matcher = $this->createRequestMatcher($container, $uploadRule[1][0]);
        $this->assertFalse($matcher->matches(Request::create('/upload', 'HEAD')));
        $this->assertTrue($matcher->matches(Request::create('/upload', 'POST')));
    }

    public function testFirewallRestrictedToMethodsOnly()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'preflight' => ['methods' => ['OPTIONS'], 'security' => false],
                'main' => ['http_basic' => []],
            ],
        ]);
        $container->compile();

        $map = $container->getDefinition('security.firewall.map')->getArgument(1)->getValues();
        $this->assertNull($map['security.firewall.map.context.main']);

        $matcher = $this->createRequestMatcher($container, $map['security.firewall.map.context.preflight']);
        $this->assertTrue($matcher->matches(Request::create('/api', 'OPTIONS')));
        $this->assertFalse($matcher->matches(Request::create('/api', 'GET')));
        $this->assertFalse($matcher->matches(Request::create('/api', 'POST')));
    }

    private function createRequestMatcher(ContainerBuilder $container, $reference): RequestMatcherInterface
    {
        $definition = $container->getDefinition((string) $reference);
        $class = $definition->getClass();

        return new $class(...$definition->getArguments());
    }

    public function testRemovesExpressionCacheWarmerDefinitionIfNoExpressions()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
        ]);
        $container->compile();

        $this->assertFalse($container->hasDefinition('security.cache_warmer.expression'));
    }

    public function testRegisterTheUserProviderAlias()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => null,
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->hasAlias(UserProviderInterface::class));
    }

    public function testDoNotRegisterTheUserProviderAliasWithMultipleProviders()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => ['provider' => 'second'],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->has(UserProviderInterface::class));
    }

    /**
     * @group legacy
     */
    public function testFirewallWithNoUserProviderTriggerDeprecation()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,

            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'custom_authenticator' => 'my_authenticator',
                ],
            ],
        ]);

        $this->expectDeprecation('Since symfony/security-bundle 5.4: Not configuring explicitly the provider for the "some_firewall" firewall is deprecated because it\'s ambiguous as there is more than one registered provider. Set the "provider" key to one of the configured providers, even if your custom authenticators don\'t use it.');

        $container->compile();
    }

    /**
     * @dataProvider sessionConfigurationProvider
     *
     * @group legacy
     */
    public function testRememberMeCookieInheritFrameworkSessionCookie($config, $samesite, $secure)
    {
        $container = $this->getRawContainer();

        $container->registerExtension(new FrameworkExtension());
        $container->setParameter('kernel.bundles_metadata', []);
        $container->setParameter('kernel.project_dir', __DIR__);
        $container->setParameter('kernel.cache_dir', __DIR__);
        $container->setParameter('kernel.container_class', 'FooContainer');

        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'form_login' => null,
                    'remember_me' => [],
                ],
            ],
        ]);
        $container->loadFromExtension('framework', [
            'session' => $config,
        ]);

        $container->compile();

        $definition = $container->getDefinition('security.authentication.rememberme.services.simplehash.default');

        $this->assertEquals($samesite, $definition->getArgument(3)['samesite']);
        $this->assertEquals($secure, $definition->getArgument(3)['secure']);
        $this->assertSame('%kernel.secret%', $definition->getArgument(1));
    }

    /**
     * @dataProvider acceptableIpsProvider
     */
    public function testAcceptableAccessControlIps($ips)
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
            'access_control' => [
                ['ips' => $ips, 'path' => '/somewhere', 'roles' => 'IS_AUTHENTICATED_FULLY'],
            ],
        ]);

        $container->compile();

        $this->assertTrue(true, 'Ip addresses is successfully consumed: '.(\is_string($ips) ? $ips : json_encode($ips)));
    }

    public function testRememberMeCookieIsClearedByTheFirewallsOfItsContext()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'admin' => ['pattern' => '^/admin', 'context' => 'shared', 'http_basic' => [], 'logout' => ['path' => '/admin/logout']],
                'api' => ['pattern' => '^/api', 'context' => 'shared', 'stateless' => true, 'http_basic' => []],
                'public' => ['pattern' => '^/public', 'context' => 'shared', 'security' => false],
                'other' => ['pattern' => '^/other', 'form_login' => ['check_path' => '/other/login_check'], 'remember_me' => ['secret' => 'very']],
                'main' => ['context' => 'shared', 'form_login' => [], 'remember_me' => ['secret' => 'very']],
            ],
        ]);

        $container->compile();

        $this->assertSame([
            ['dispatcher' => 'security.event_dispatcher.admin', 'event' => LogoutEvent::class, 'method' => 'clearCookie'],
            ['dispatcher' => 'security.event_dispatcher.admin', 'event' => TokenDeauthenticatedEvent::class, 'method' => 'clearCookie'],
        ], $container->getDefinition('security.listener.remember_me.main')->getTag('kernel.event_listener'));
        $this->assertSame([], $container->getDefinition('security.listener.remember_me.other')->getTag('kernel.event_listener'));
    }

    public function testSessionIsMigratedOnLogoutWhenItIsNotInvalidated()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'invalidated' => ['pattern' => '^/invalidated', 'http_basic' => [], 'logout' => ['path' => '/invalidated/logout']],
                'migrated' => ['pattern' => '^/migrated', 'http_basic' => [], 'logout' => ['path' => '/migrated/logout', 'invalidate_session' => false]],
                'stateless' => ['pattern' => '^/stateless', 'stateless' => true, 'http_basic' => [], 'logout' => ['path' => '/stateless/logout', 'invalidate_session' => false]],
            ],
        ]);

        $container->compile();

        $this->assertSame([], $container->getDefinition('security.logout.listener.session.invalidated')->getArguments());
        $this->assertSame([false], $container->getDefinition('security.logout.listener.session.migrated')->getArguments());
        $this->assertSame([['dispatcher' => 'security.event_dispatcher.migrated']], $container->getDefinition('security.logout.listener.session.migrated')->getTag('kernel.event_subscriber'));
        $this->assertFalse($container->hasDefinition('security.logout.listener.session.stateless'));
    }

    public function testCustomRememberMeHandler()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'default' => [
                    'remember_me' => ['secret' => 'very', 'service' => 'custom_remember_me'],
                ],
            ],
        ]);

        $container->compile();

        $handler = $container->getDefinition('security.authenticator.remember_me_handler.default');
        $this->assertEquals(\stdClass::class, $handler->getClass());
        $this->assertEquals([['firewall' => 'default']], $handler->getTag('security.remember_me_handler'));
    }

    public function testCustomRememberMeHandlerGetsTheOptionsOfTheFirewall()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', TestRememberMeHandler::class)
            ->setArguments([new Reference('user_provider'), new Reference('request_stack')]);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'default' => [
                    'remember_me' => [
                        'secret' => 'very',
                        'service' => 'custom_remember_me',
                        'name' => 'MYCOOKIE',
                        'lifetime' => 3600,
                        'secure' => true,
                        'samesite' => 'strict',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $options = $container->getDefinition('security.authenticator.remember_me_handler.default')->getArgument(2);
        $this->assertSame('MYCOOKIE', $options['name']);
        $this->assertSame(3600, $options['lifetime']);
        $this->assertTrue($options['secure']);
        $this->assertSame('strict', $options['samesite']);
        $this->assertSame([], $container->getDefinition('custom_remember_me')->getArguments()[2] ?? []);
    }

    public function testCustomRememberMeHandlerKeepsItsOwnOptions()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', TestRememberMeHandler::class)
            ->setArguments([new Reference('user_provider'), new Reference('request_stack')])
            ->setArgument('$options', ['lifetime' => 60]);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'default' => [
                    'remember_me' => [
                        'secret' => 'very',
                        'service' => 'custom_remember_me',
                        'lifetime' => 3600,
                        'secure' => true,
                    ],
                ],
            ],
        ]);

        $container->compile();

        $options = $container->getDefinition('security.authenticator.remember_me_handler.default')->getArgument('$options');
        $this->assertSame(60, $options['lifetime']);
        $this->assertTrue($options['secure']);
    }

    public function testAutowiredCustomRememberMeHandlerKeepsTheDefaultValueOfItsOptions()
    {
        $container = $this->getRawContainer();
        $container->addCompilerPass(new AutowirePass(), PassConfig::TYPE_OPTIMIZE, 1);

        $container->register('test.user_provider', InMemoryUserProvider::class);
        $container->setAlias(UserProviderInterface::class, 'test.user_provider');
        $container->register('request_stack', RequestStack::class);
        $container->setAlias(RequestStack::class, 'request_stack');
        $container->register('logger', NullLogger::class);
        $container->setAlias(LoggerInterface::class, 'logger');
        $container->register('custom_remember_me', TestRememberMeHandlerWithDefaultOptions::class)->setAutowired(true);
        $container->setAlias('test.remember_me_handler', 'security.authenticator.remember_me_handler.default')->setPublic(true);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'default' => [
                    'remember_me' => [
                        'secret' => 'very',
                        'service' => 'custom_remember_me',
                        'secure' => true,
                    ],
                ],
            ],
        ]);

        $container->compile();

        $options = $container->get('test.remember_me_handler')->getOptions();
        $this->assertSame(60, $options['lifetime']);
        $this->assertTrue($options['secure']);
    }

    public function testSecretRememberMeHasher()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'default' => [
                    'remember_me' => ['secret' => 'very'],
                ],
            ],
        ]);

        $container->compile();

        $handler = $container->getDefinition('security.authenticator.remember_me_signature_hasher.default');
        $this->assertSame('very', $handler->getArgument(2));
    }

    public function testRememberMeSignaturesAreBoundToTheUserProvider()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],
            'firewalls' => [
                'main' => [
                    'provider' => 'second',
                    'form_login' => null,
                    'remember_me' => ['secret' => 'very'],
                ],
            ],
        ]);

        $container->compile();

        $hasher = $container->getDefinition('security.authenticator.remember_me_signature_hasher.main');
        $this->assertSame('remember_me:bar', $hasher->getArgument('$purpose'));
        $this->assertCount(5, array_filter(array_keys($hasher->getArguments()), 'is_int'));
    }

    /**
     * @dataProvider provideLoginLinkPurposes
     */
    public function testLoginLinkSignaturesAreBoundToTheUserProviderWhenThereAreSeveral(array $providers, string $expectedPurpose)
    {
        $container = $this->getRawContainer();

        $container->register('cache.app', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => $providers,
            'firewalls' => [
                'main' => [
                    'provider' => 'first',
                    'login_link' => ['check_route' => 'login_check', 'signature_properties' => ['id']],
                ],
            ],
        ]);

        $container->compile();

        $arguments = $container->getDefinition('security.authenticator.login_link_signature_hasher.main')->getArguments();
        $this->assertSame($expectedPurpose, $arguments['$purpose'] ?? $arguments[5]);
    }

    public static function provideLoginLinkPurposes(): iterable
    {
        yield 'one provider' => [['first' => ['id' => 'foo']], 'login_link'];
        yield 'several providers' => [['first' => ['id' => 'foo'], 'second' => ['id' => 'bar']], 'login_link:foo'];
    }

    /**
     * @dataProvider providePersistentRememberMeRealms
     */
    public function testPersistentRememberMeTokensAreBoundToTheUserProviderWhenThereAreSeveral(array $providers, ?string $expectedRealm)
    {
        $container = $this->getRawContainer();

        $container->register('token_provider', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => $providers,
            'firewalls' => [
                'main' => [
                    'provider' => 'first',
                    'form_login' => null,
                    'remember_me' => ['token_provider' => 'token_provider'],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame($expectedRealm, $container->getDefinition('security.authenticator.remember_me_handler.main')->getArgument(7));
    }

    public static function providePersistentRememberMeRealms(): iterable
    {
        yield 'one provider' => [['first' => ['id' => 'foo']], null];
        yield 'several providers' => [['first' => ['id' => 'foo'], 'second' => ['id' => 'bar']], 'foo'];
    }

    /**
     * @group legacy
     *
     * @dataProvider provideLegacyRememberMeRealms
     */
    public function testLegacyRememberMeServicesAreBoundToTheirUserProvidersWhenThereAreSeveral(array $providers, array $rememberMe, string $servicesId, ?string $expectedRealm)
    {
        $container = $this->getRawContainer();

        $container->register('token_provider', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => false,
            'providers' => $providers,
            'firewalls' => [
                'main' => [
                    'provider' => 'first',
                    'form_login' => null,
                    'remember_me' => $rememberMe + ['secret' => 'baz'],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame($expectedRealm, $container->getDefinition($servicesId)->getArguments()['$realm'] ?? null);
    }

    public static function provideLegacyRememberMeRealms(): iterable
    {
        $providers = ['first' => ['id' => 'foo'], 'second' => ['id' => 'bar']];

        yield 'one provider' => [['first' => ['id' => 'foo']], [], 'security.authentication.rememberme.services.simplehash.main', null];
        yield 'several providers' => [$providers, [], 'security.authentication.rememberme.services.simplehash.main', 'foo'];
        yield 'several providers, persistent tokens' => [$providers, ['token_provider' => 'token_provider'], 'security.authentication.rememberme.services.persistent.main', 'foo'];
        yield 'user_providers option' => [$providers, ['user_providers' => ['second', 'first']], 'security.authentication.rememberme.services.simplehash.main', "security.user.provider.concrete.second\nsecurity.user.provider.concrete.first"];
    }

    /**
     * @group legacy
     */
    public function testLegacyRememberMeServiceIsNotGivenARealm()
    {
        $container = $this->getRawContainer();

        $container->register('app.remember_me', \stdClass::class)->setArguments([[], '', '', []]);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => false,
            'providers' => ['first' => ['id' => 'foo'], 'second' => ['id' => 'bar']],
            'firewalls' => [
                'main' => [
                    'provider' => 'first',
                    'form_login' => null,
                    'remember_me' => ['secret' => 'baz', 'service' => 'app.remember_me'],
                ],
            ],
        ]);

        $container->compile();

        $this->assertCount(4, $container->getDefinition('app.remember_me.main')->getArguments());
    }

    public function testSecretRememberMeHandler()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', \stdClass::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'default' => [
                    'remember_me' => ['secret' => 'very', 'token_provider' => 'token_provider_id'],
                ],
            ],
        ]);

        $container->compile();

        $handler = $container->getDefinition('security.authenticator.remember_me_handler.default');
        $this->assertSame('very', $handler->getArgument(1));
    }

    public static function sessionConfigurationProvider(): array
    {
        return [
            [
                false,
                null,
                false,
            ],
            [
                [
                    'storage_factory_id' => 'session.storage.factory.native',
                    'cookie_secure' => true,
                    'cookie_samesite' => 'lax',
                    'save_path' => null,
                ],
                'lax',
                true,
            ],
        ];
    }

    public static function acceptableIpsProvider(): iterable
    {
        yield [['127.0.0.1']];
        yield ['127.0.0.1'];
        yield ['127.0.0.1, 127.0.0.2'];
        yield ['127.0.0.1/8, 127.0.0.2/16'];
        yield [['127.0.0.1/8, 127.0.0.2/16']];
        yield [['127.0.0.1/8', '127.0.0.2/16']];
    }

    public function testSwitchUserWithSeveralDefinedProvidersButNoFirewallRootProviderConfigured()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],

            'firewalls' => [
                'foobar' => [
                    'switch_user' => [
                        'provider' => 'second',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertEquals(new Reference('security.user.provider.concrete.second'), $container->getDefinition('security.authentication.switchuser_listener.foobar')->getArgument(1));
    }

    public function testInvalidAccessControlWithEmptyRow()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
            'access_control' => [
                [],
                ['path' => '/admin', 'roles' => 'ROLE_ADMIN'],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('One or more access control items are empty. Did you accidentally add lines only containing a "-" under "security.access_control"?');
        $container->compile();
    }

    public function testValidAccessControlWithEmptyRow()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
            'access_control' => [
                ['path' => '^/login'],
                ['path' => '^/', 'roles' => 'ROLE_USER'],
            ],
        ]);

        $container->compile();

        $this->assertTrue(true, 'extension throws an InvalidConfigurationException if there is one more more empty access control items');
    }

    /**
     * @group legacy
     *
     * @dataProvider provideEntryPointFirewalls
     */
    public function testAuthenticatorManagerEnabledEntryPoint(array $firewall, $entryPointId)
    {
        $container = $this->getRawContainer();
        $container->register(AppCustomAuthenticator::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'users'],
            ],

            'firewalls' => [
                'main' => $firewall,
            ],
        ]);

        $container->compile();

        $this->assertEquals($entryPointId, (string) $container->getDefinition('security.firewall.map.config.main')->getArgument(7));
        $this->assertEquals($entryPointId, (string) $container->getDefinition('security.exception_listener.main')->getArgument(4));
    }

    public static function provideEntryPointFirewalls(): iterable
    {
        // only one entry point available
        yield [['http_basic' => true], 'security.authenticator.http_basic.main'];
        // explicitly configured by authenticator key
        yield [['form_login' => true, 'http_basic' => true, 'entry_point' => 'form_login'], 'security.authenticator.form_login.main'];
        // explicitly configured another service
        yield [['form_login' => true, 'entry_point' => EntryPointStub::class], EntryPointStub::class];
        // no entry point required
        yield [['json_login' => true], null];

        // only one guard authenticator entry point available
        yield [[
            'guard' => ['authenticators' => [AppCustomAuthenticator::class]],
        ], 'security.authenticator.guard.main.0'];
    }

    /**
     * @dataProvider provideEntryPointRequiredData
     */
    public function testEntryPointRequired(array $firewall, string $messageRegex)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches($messageRegex);

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'users'],
            ],

            'firewalls' => [
                'main' => $firewall,
            ],
        ]);

        $container->compile();
    }

    public static function provideEntryPointRequiredData(): iterable
    {
        // more than one entry point available and not explicitly set
        yield [
            ['http_basic' => true, 'form_login' => true],
            '/Because you have multiple authenticators in firewall "main", you need to set the "entry_point" key to one of your authenticators \("form_login", "http_basic"\) or a service ID implementing/',
        ];
    }

    /**
     * @group legacy
     */
    public function testAlwaysAuthenticateBeforeGrantingCannotBeTrueWithAuthenticatorManager()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The security option "always_authenticate_before_granting" cannot be used when "enable_authenticator_manager" is set to true. If you rely on this behavior, set it to false.');

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'always_authenticate_before_granting' => true,
            'firewalls' => ['main' => []],
        ]);

        $container->compile();
    }

    /**
     * @dataProvider provideConfigureCustomAuthenticatorData
     */
    public function testConfigureCustomAuthenticator(array $firewall, array $expectedAuthenticators)
    {
        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'providers' => [
                'first' => ['id' => 'users'],
            ],

            'firewalls' => [
                'main' => $firewall,
            ],
        ]);

        $container->compile();

        $this->assertEquals($expectedAuthenticators, array_map('strval', $container->getDefinition('security.authenticator.manager.main')->getArgument(0)));
    }

    public static function provideConfigureCustomAuthenticatorData(): iterable
    {
        yield [
            ['custom_authenticator' => TestAuthenticator::class],
            [TestAuthenticator::class],
        ];

        yield [
            ['custom_authenticators' => [TestAuthenticator::class, HttpBasicAuthenticator::class]],
            [TestAuthenticator::class, HttpBasicAuthenticator::class],
        ];
    }

    public function testCompilesWithoutSessionListenerWithStatelessFirewallWithAuthenticatorManager()
    {
        $container = $this->getRawContainer();

        $firewallId = 'stateless_firewall';
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                $firewallId => [
                    'pattern' => '/.*',
                    'stateless' => true,
                    'http_basic' => null,
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->has('security.listener.session.'.$firewallId));
    }

    public function testCompilesWithSessionListenerWithStatefulllFirewallWithAuthenticatorManager()
    {
        $container = $this->getRawContainer();

        $firewallId = 'statefull_firewall';
        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                $firewallId => [
                    'pattern' => '/.*',
                    'stateless' => false,
                    'http_basic' => null,
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->has('security.listener.session.'.$firewallId));
    }

    /**
     * @dataProvider provideUserCheckerConfig
     */
    public function testUserCheckerWithAuthenticatorManager(array $config, string $expectedUserCheckerClass)
    {
        $container = $this->getRawContainer();
        $container->register(TestUserChecker::class);

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'firewalls' => [
                'main' => array_merge([
                    'pattern' => '/.*',
                    'http_basic' => true,
                ], $config),
            ],
        ]);

        $container->compile();

        $userCheckerId = (string) $container->getDefinition('security.listener.user_checker.main')->getArgument(0);
        $this->assertTrue($container->has($userCheckerId));
        $this->assertEquals($expectedUserCheckerClass, $container->findDefinition($userCheckerId)->getClass());
    }

    public static function provideUserCheckerConfig(): iterable
    {
        yield [[], InMemoryUserChecker::class];
        yield [['user_checker' => TestUserChecker::class], TestUserChecker::class];
    }

    /**
     * @group legacy
     */
    public function testConfigureCustomFirewallListener()
    {
        $container = $this->getRawContainer();
        /** @var SecurityExtension $extension */
        $extension = $container->getExtension('security');
        $extension->addSecurityListenerFactory(new TestFirewallListenerFactory());

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => [
                    'custom_listener' => true,
                ],
            ],
        ]);

        $container->compile();

        /** @var IteratorArgument $listenersIteratorArgument */
        $listenersIteratorArgument = $container->getDefinition('security.firewall.map.context.main')->getArgument(0);
        $firewallListeners = array_map('strval', $listenersIteratorArgument->getValues());
        $this->assertContains('custom_firewall_listener_id', $firewallListeners);
    }

    /**
     * @group legacy
     */
    public function testLegacyAuthorizationManagerSignature()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'always_authenticate_before_granting' => true,
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);

        $container->compile();

        $args = $container->getDefinition('security.authorization_checker')->getArguments();
        $this->assertEquals('security.token_storage', (string) $args[0]);
        $this->assertEquals('security.authentication.manager', (string) $args[1]);
        $this->assertEquals('security.access.decision_manager', (string) $args[2]);
        $this->assertEquals('%security.access.always_authenticate_before_granting%', (string) $args[3]);
    }

    public function testCustomHasherWithMigrateFrom()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'enable_authenticator_manager' => true,
            'password_hashers' => [
                'legacy' => 'md5',
                'App\User' => [
                    'id' => 'App\Security\CustomHasher',
                    'migrate_from' => 'legacy',
                ],
            ],
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);

        $container->compile();

        $hashersMap = $container->getDefinition('security.password_hasher_factory')->getArgument(0);

        $this->assertArrayHasKey('App\User', $hashersMap);
        $this->assertEquals($hashersMap['App\User'], [
            'instance' => new Reference('App\Security\CustomHasher'),
            'migrate_from' => ['legacy'],
        ]);
    }

    protected function getRawContainer()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $security = new SecurityExtension();
        $container->registerExtension($security);

        $container->getCompilerPassConfig()->setOptimizationPasses([new ResolveChildDefinitionsPass()]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);

        $bundle = new SecurityBundle();
        $bundle->build($container);

        return $container;
    }

    protected function getContainer()
    {
        $container = $this->getRawContainer();
        $container->compile();

        return $container;
    }
}

class TestAuthenticator implements AuthenticatorInterface
{
    public function supports(Request $request): ?bool
    {
    }

    public function authenticate(Request $request): Passport
    {
    }

    public function createAuthenticatedToken(PassportInterface $passport, string $firewallName): TokenInterface
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
    }
}

class TestRememberMeHandler extends AbstractRememberMeHandler
{
    public function createRememberMeCookie(UserInterface $user): void
    {
    }

    protected function processRememberMe(RememberMeDetails $rememberMeDetails, UserInterface $user): void
    {
    }

    public function getOptions(): array
    {
        return $this->options;
    }
}

class TestRememberMeHandlerWithDefaultOptions extends TestRememberMeHandler
{
    public function __construct(UserProviderInterface $userProvider, RequestStack $requestStack, array $options = ['lifetime' => 60], ?LoggerInterface $logger = null)
    {
        parent::__construct($userProvider, $requestStack, $options, $logger);
    }
}

class TestUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user)
    {
    }

    public function checkPostAuth(UserInterface $user)
    {
    }
}

class TestFirewallListenerFactory implements SecurityFactoryInterface, FirewallListenerFactoryInterface
{
    public function createListeners(ContainerBuilder $container, string $firewallName, array $config): array
    {
        $container->register('custom_firewall_listener_id', \stdClass::class);

        return ['custom_firewall_listener_id'];
    }

    public function create(ContainerBuilder $container, string $id, array $config, string $userProvider, ?string $defaultEntryPoint): array
    {
        $container->register('provider_id', \stdClass::class);
        $container->register('listener_id', \stdClass::class);

        return ['provider_id', 'listener_id', $defaultEntryPoint];
    }

    public function getPosition(): string
    {
        return 'form';
    }

    public function getKey(): string
    {
        return 'custom_listener';
    }

    public function addConfiguration(NodeDefinition $builder)
    {
    }
}
