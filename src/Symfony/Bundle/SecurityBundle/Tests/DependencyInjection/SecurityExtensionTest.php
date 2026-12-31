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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\AuthenticatorFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\FirewallListenerFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Fixtures\UserProviderFactory\CustomProviderFactory;
use Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Fixtures\UserProviderFactory\DummyProviderFactory;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveReferencesToAliasesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\Extension\PasswordHasher\PasswordHasherExtension;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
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
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\RememberMe\AbstractRememberMeHandler;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

class SecurityExtensionTest extends TestCase
{
    public function testLdapAndNonLdapVariantsOfTheSameAuthenticatorCanShareAFirewall()
    {
        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => [
                    'entry_point' => 'form_login',
                    'form_login' => ['check_path' => '/login_check'],
                    'form_login_ldap' => ['service' => 'Symfony\\Component\\Ldap\\Ldap', 'check_path' => '/login_check_ldap'],
                ],
            ],
        ]);
        $container->compile();

        $plain = $container->getDefinition('security.authenticator.form_login.main');
        $this->assertSame('/login_check', $plain->getArgument(4)['check_path']);

        $decorated = $container->getDefinition('security.authenticator.form_login_ldap.main')->getArgument(0);
        $this->assertSame('security.authenticator.form_login_ldap.main.inner', (string) $decorated);
        $this->assertSame('/login_check_ldap', $container->getDefinition((string) $decorated)->getArgument(4)['check_path']);
    }

    public function testAttributeExpressionLanguagesAreLazy()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['security' => false]],
        ]);
        $container->compile();

        $this->assertTrue($container->getDefinition('security.is_granted_attribute_expression_language')->isLazy());
        $this->assertTrue($container->getDefinition('security.is_csrf_token_valid_attribute_expression_language')->isLazy());
    }

    public function testFormPasswordHasherListenerIsReset()
    {
        if (!class_exists(PasswordHasherExtension::class)) {
            $this->markTestSkipped('Requires symfony/form 6.2 or higher.');
        }

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['security' => false]],
        ]);
        $container->compile();

        $this->assertSame([['method' => 'reset', 'on_invalid' => 'ignore']], $container->getDefinition('form.listener.password_hasher')->getTag('kernel.reset'));
    }

    public function testInvalidCheckPath()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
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

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The check_path "/some_area/login_check" for login method "form_login" is not matched by the firewall pattern "/secured_area/.*".');

        $container->compile();
    }

    public function testFirewallWithCustomUserProvider()
    {
        $container = $this->getRawContainer();

        $extension = $container->getExtension('security');
        $extension->addUserProviderFactory(new CustomProviderFactory());

        $container->loadFromExtension('security', [
            'providers' => [
                'my_app_provider' => [
                    'custom' => [
                        'foo' => 'baz',
                    ],
                ],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->hasDefinition('security.user.provider.concrete.my_app_provider'));
        $this->assertEquals('baz', $container->getDefinition('security.user.provider.concrete.my_app_provider')->getArgument('$foo'));
    }

    public function testFirewallWithInvalidUserProvider()
    {
        $container = $this->getRawContainer();

        $extension = $container->getExtension('security');
        $extension->addUserProviderFactory(new CustomProviderFactory());

        $container->loadFromExtension('security', [
            'providers' => [
                'my_app_provider' => [
                    'some_other' => [
                        'bar' => 'baz',
                    ],
                ],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "some_other" under "security.providers.my_app_provider". Available options are "chain", "custom", "id", "ldap", "memory".');

        $container->compile();
    }

    public function testFirewallWithInvalidUserProviderConfig()
    {
        $container = $this->getRawContainer();

        $extension = $container->getExtension('security');
        $extension->addUserProviderFactory(new CustomProviderFactory());

        $container->loadFromExtension('security', [
            'providers' => [
                'my_app_provider' => [
                    'custom' => [
                        'bar' => 'baz',
                    ],
                ],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "bar" under "security.providers.my_app_provider.custom". Available option is "foo".');

        $container->compile();
    }

    public function testFirewallWithUserProviderWithoutConfig()
    {
        $container = $this->getRawContainer();

        $extension = $container->getExtension('security');
        $extension->addUserProviderFactory(new DummyProviderFactory());

        $container->loadFromExtension('security', [
            'providers' => [
                'my_app_provider' => [
                    'foo' => null,
                ],
                'my_other_app_provider' => [
                    'foo' => [],
                ],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'pattern' => '/.*',
                    'http_basic' => [
                        'provider' => 'my_app_provider',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->hasDefinition('security.user.provider.concrete.my_app_provider'));
        $this->assertTrue($container->hasDefinition('security.user.provider.concrete.my_other_app_provider'));
    }

    public function testDisableRoleHierarchyVoter()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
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

    public function testSwitchUserNotStatelessOnStatelessFirewall()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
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

    public function testRoleHierarchyDumpCommandIsRegisteredWithRoleHierarchy()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'role_hierarchy' => [
                'ROLE_ADMIN' => ['ROLE_USER'],
                'ROLE_SUPER_ADMIN' => ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'],
            ],
            'firewalls' => [
                'some_firewall' => [
                ],
            ],
        ]);
        $container->compile();

        $this->assertTrue($container->hasDefinition('security.command.role_hierarchy_dump'));
    }

    public function testPerListenerProvider()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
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
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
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

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Not configuring explicitly the provider for the "http_basic" authenticator on "ambiguous" firewall is ambiguous as there is more than one registered provider. Set the "provider" key to one of the configured providers, even if your custom authenticators don\'t use it.');

        $container->compile();
    }

    public function testPerListenerProviderWithRememberMeAndAnonymous()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => [
                'first' => ['id' => 'foo'],
                'second' => ['id' => 'bar'],
            ],

            'firewalls' => [
                'default' => [
                    'form_login' => ['provider' => 'second'],
                    'remember_me' => [],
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
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => ['form_login' => null, 'remember_me' => ['secret' => 'baz']],
            ],
        ]);

        $container->compile();

        $this->assertSame(\stdClass::class, $container->getDefinition('cache.security_token_verifier')->getClass());
    }

    #[DataProvider('provideRememberMeProviderConfigs')]
    public function testRememberMeUsesTheProviderOfTheAuthenticatorsThatSupportIt(array $firewall, string $expectedProvider)
    {
        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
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

    #[DataProvider('provideRememberMeConfigsWithDifferentProviders')]
    public function testRememberMeRejectsDifferentProvidersForTheAuthenticatorsThatSupportIt(array $firewall, string $expectedMessage)
    {
        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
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
        yield 'form_login and json_login' => [
            ['form_login' => ['provider' => 'first'], 'json_login' => ['provider' => 'second']],
            'Remember-me on firewall "main" needs the "form_login", "json_login" authenticators to use the same user provider.',
        ];
        yield 'form_login and json_login_ldap' => [
            ['entry_point' => 'form_login', 'form_login' => ['provider' => 'first'], 'json_login_ldap' => ['provider' => 'second', 'service' => 'app.ldap']],
            'Remember-me on firewall "main" needs the "form_login", "json_login_ldap" authenticators to use the same user provider.',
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

    public function testRegisterAccessControlWithSpecifiedRequestMatcherService()
    {
        $container = $this->getRawContainer();

        $requestMatcherId = 'My\Test\RequestMatcher';
        $requestMatcher = new PathRequestMatcher('/');
        $container->set($requestMatcherId, $requestMatcher);

        $container->loadFromExtension('security', [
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
                ['request_matcher' => $requestMatcherId],
            ],
        ]);

        $container->compile();
        $accessMap = $container->getDefinition('security.access_map');
        $this->assertCount(1, $accessMap->getMethodCalls());
        $call = $accessMap->getMethodCalls()[0];
        $this->assertSame('add', $call[0]);
        $args = $call[1];
        $this->assertCount(3, $args);
        $this->assertSame($requestMatcherId, (string) $args[0]);
    }

    #[DataProvider('provideAdditionalRequestMatcherConstraints')]
    public function testRegisterAccessControlWithRequestMatcherAndAdditionalOptionsThrowsInvalidException(array $additionalConstraints)
    {
        $container = $this->getRawContainer();

        $requestMatcherId = 'My\Test\RequestMatcher';
        $requestMatcher = new PathRequestMatcher('/');
        $container->set($requestMatcherId, $requestMatcher);

        $container->loadFromExtension('security', [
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
                array_merge(['request_matcher' => $requestMatcherId], $additionalConstraints),
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "request_matcher" option should not be specified alongside other options. Consider integrating your constraints inside your RequestMatcher directly.');

        $container->compile();
    }

    public static function provideAdditionalRequestMatcherConstraints()
    {
        yield 'Invalid configuration with path' => [['path' => '^/url']];
        yield 'Invalid configuration with host' => [['host' => 'example.com']];
        yield 'Invalid configuration with port' => [['port' => 80]];
        yield 'Invalid configuration with methods' => [['methods' => ['POST']]];
        yield 'Invalid configuration with ips' => [['ips' => ['0.0.0.0']]];
        yield 'Invalid configuration with attributes' => [['attributes' => ['_route' => 'foo_route']]];
        yield 'Invalid configuration with route' => [['route' => 'foo_route']];
    }

    public function testRegisterAccessControlWithSpecifiedAttributes()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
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
                ['attributes' => ['_route' => 'foo_route']],
            ],
        ]);

        $container->compile();

        $accessMap = $container->getDefinition('security.access_map');
        $this->assertCount(1, $accessMap->getMethodCalls());
        $call = $accessMap->getMethodCalls()[0];
        $this->assertSame('add', $call[0]);
        $args = $call[1];

        $chainRequestMatcherDefinition = $container->getDefinition((string) $args[0]);
        $chainRequestMatcherConstructorArguments = $chainRequestMatcherDefinition->getArguments();
        $attributesRequestMatcher = $container->getDefinition((string) $chainRequestMatcherConstructorArguments[0][0]);

        $this->assertCount(1, $attributesRequestMatcher->getArguments());
        $this->assertArrayHasKey('_route', $attributesRequestMatcher->getArgument(0));
        $this->assertSame('foo_route', $attributesRequestMatcher->getArgument(0)['_route']);
    }

    public function testRegisterAccessControlWithSpecifiedRoute()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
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
                ['route' => 'foo_route'],
            ],
        ]);

        $container->compile();

        $accessMap = $container->getDefinition('security.access_map');
        $this->assertCount(1, $accessMap->getMethodCalls());
        $call = $accessMap->getMethodCalls()[0];
        $this->assertSame('add', $call[0]);
        $args = $call[1];

        $chainRequestMatcherDefinition = $container->getDefinition((string) $args[0]);
        $chainRequestMatcherConstructorArguments = $chainRequestMatcherDefinition->getArguments();
        $attributesRequestMatcher = $container->getDefinition((string) $chainRequestMatcherConstructorArguments[0][0]);

        $this->assertCount(1, $attributesRequestMatcher->getArguments());
        $this->assertArrayHasKey('_route', $attributesRequestMatcher->getArgument(0));
        $this->assertSame('foo_route', $attributesRequestMatcher->getArgument(0)['_route']);
    }

    public function testRegisterAccessControlWithSpecifiedAttributesThrowsException()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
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
                ['route' => 'anything', 'attributes' => ['_route' => 'foo_route']],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "route" option should not be specified alongside "attributes._route" option. Use just one of the options.');

        $container->compile();
    }

    #[DataProvider('provideFalsyAllowIf')]
    public function testFalsyAllowIfIsKeptAsAnExpression($allowIf, string $expectedExpression)
    {
        $container = $this->getRawContainer();
        $container->setParameter('closed', false);

        $container->loadFromExtension('security', [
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
        $arguments = [];

        foreach ($definition->getArguments() as $argument) {
            if (\is_array($argument)) {
                $argument = \array_map(fn ($child) => $child instanceof Reference ? $this->createRequestMatcher($container, $child) : $child, $argument);
            } elseif ($argument instanceof Reference) {
                $argument = $this->createRequestMatcher($container, $argument);
            }

            $arguments[] = $argument;
        }

        return new $class(...$arguments);
    }

    public function testRemovesExpressionCacheWarmerDefinitionIfNoExpressions()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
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

    #[DataProvider('acceptableIpsProvider')]
    public function testAcceptableAccessControlIps($ips)
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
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
            'firewalls' => [
                'default' => [
                    'remember_me' => ['service' => 'custom_remember_me'],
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

    #[DataProvider('provideLoginLinkPurposes')]
    public function testLoginLinkSignaturesAreBoundToTheUserProviderWhenThereAreSeveral(array $providers, string $expectedPurpose)
    {
        $container = $this->getRawContainer();

        $container->register('cache.app', \stdClass::class);
        $container->loadFromExtension('security', [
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

    #[DataProvider('providePersistentRememberMeRealms')]
    public function testPersistentRememberMeTokensAreBoundToTheUserProviderWhenThereAreSeveral(array $providers, ?string $expectedRealm)
    {
        $container = $this->getRawContainer();

        $container->register('token_provider', \stdClass::class);
        $container->loadFromExtension('security', [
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

        $this->assertSame($expectedRealm, $container->getDefinition('security.authenticator.remember_me_handler.main')->getArgument(8));
    }

    public static function providePersistentRememberMeRealms(): iterable
    {
        yield 'one provider' => [['first' => ['id' => 'foo']], null];
        yield 'several providers' => [['first' => ['id' => 'foo'], 'second' => ['id' => 'bar']], 'foo'];
    }

    public function testRememberMeSignaturePropertiesDefaultToPassword()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'remember_me' => ['secret' => 'very'],
                ],
            ],
        ]);

        $container->compile();

        $hasher = $container->getDefinition('security.authenticator.remember_me_signature_hasher.default');
        $this->assertSame(['password'], $hasher->getArgument(1));
    }

    public function testRememberMeSignaturePropertiesAreImplicitByDefaultWithATokenProvider()
    {
        $container = $this->getRawContainer();

        $container->register('custom_token_provider', \stdClass::class);
        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'remember_me' => ['token_provider' => 'custom_token_provider'],
                ],
            ],
        ]);

        $container->compile();

        $handler = $container->getDefinition('security.authenticator.remember_me_handler.default');
        $this->assertNull($handler->getArgument(6));
    }

    public function testRememberMeSignaturePropertiesAreBoundToTokensWhenConfigured()
    {
        $container = $this->getRawContainer();

        $container->register('custom_token_provider', \stdClass::class);
        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'remember_me' => [
                        'token_provider' => 'custom_token_provider',
                        'signature_properties' => ['email', 'password'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $handler = $container->getDefinition('security.authenticator.remember_me_handler.default');
        $this->assertSame(['email', 'password'], $handler->getArgument(6));
    }

    public function testRememberMeSignaturePropertiesCannotBeUsedWithACustomHandler()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', \stdClass::class);
        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'remember_me' => [
                        'service' => 'custom_remember_me',
                        'signature_properties' => ['password'],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You cannot use both "service" and "signature_properties" in "security.firewalls.default.remember_me" because the custom handler signs the cookies itself and the option would have no effect.');
        $container->compile();
    }

    public function testCustomRememberMeHandlerWithATokenProviderReportsTheTokenProviderConflict()
    {
        $container = $this->getRawContainer();

        $container->register('custom_remember_me', \stdClass::class);
        $container->register('custom_token_provider', \stdClass::class);
        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'remember_me' => [
                        'service' => 'custom_remember_me',
                        'token_provider' => 'custom_token_provider',
                        'signature_properties' => ['password'],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You cannot use both "service" and "token_provider" in "security.firewalls.default.remember_me".');
        $container->compile();
    }

    public function testRememberMeSignaturePropertiesCannotBeEmpty()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'default' => [
                    'remember_me' => ['signature_properties' => []],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The path "security.firewalls.default.remember_me.signature_properties" should have at least 1 element(s) defined.');
        $container->compile();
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

    #[DataProvider('provideEntryPointRequiredData')]
    public function testEntryPointRequired(array $firewall, string $messageRegex)
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => [
                'first' => ['id' => 'users'],
            ],

            'firewalls' => [
                'main' => $firewall,
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches($messageRegex);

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

    #[DataProvider('provideConfigureCustomAuthenticatorData')]
    public function testConfigureCustomAuthenticator(array $firewall, array $expectedAuthenticators)
    {
        $container = $this->getRawContainer();
        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
            'providers' => [
                'first' => ['id' => 'users'],
            ],

            'firewalls' => [
                'main' => $firewall,
            ],
        ]);

        $container->compile();

        $this->assertEquals($expectedAuthenticators, \array_map('strval', $container->getDefinition('security.authenticator.manager.main')->getArgument(0)));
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

    public function testLoginThrottlingListenerKnowsWhetherItsFirewallIsStateless()
    {
        $container = $this->getRawContainer();
        $container->register('app.rate_limiter', RequestRateLimiterInterface::class);

        $container->loadFromExtension('security', [
            'firewalls' => [
                'api' => [
                    'pattern' => '^/api',
                    'stateless' => true,
                    'http_basic' => true,
                    'login_throttling' => ['limiter' => 'app.rate_limiter'],
                ],
                'main' => [
                    'pattern' => '/.*',
                    'http_basic' => true,
                    'login_throttling' => ['limiter' => 'app.rate_limiter'],
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->getDefinition('security.listener.login_throttling.api')->getArgument(2));
        $this->assertFalse($container->getDefinition('security.listener.login_throttling.main')->getArgument(2));
    }

    public function testFirewallsSharingAContextDispatchOnTheirOwnEventDispatcher()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'admin' => [
                    'pattern' => '^/admin',
                    'context' => 'shared',
                    'http_basic' => true,
                ],
                'main' => [
                    'pattern' => '/.*',
                    'context' => 'shared',
                    'http_basic' => true,
                ],
            ],
        ]);

        $container->compile();

        $responseListeners = 0;
        foreach (['admin', 'main'] as $firewallName) {
            $listeners = $container->getDefinition('security.firewall.map.context.'.$firewallName)->getArgument(0)->getValues();
            $contextListeners = array_values(array_filter(\array_map('strval', $listeners), static fn ($id) => str_starts_with($id, 'security.context_listener.')));
            $this->assertCount(1, $contextListeners);

            $contextListener = $container->getDefinition($contextListeners[0]);
            $this->assertEquals(new Reference('security.event_dispatcher.'.$firewallName), $contextListener->getArgument(4));

            foreach ($contextListener->getTag('kernel.event_listener') as $tag) {
                $responseListeners += KernelEvents::RESPONSE === $tag['event'] ? 1 : 0;
            }
        }

        $this->assertSame(1, $responseListeners);
    }

    #[DataProvider('provideUserCheckerConfig')]
    public function testUserCheckerWithAuthenticatorManager(array $config, string $expectedUserCheckerClass)
    {
        $container = $this->getRawContainer();
        $container->register(TestUserChecker::class);

        $container->loadFromExtension('security', [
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

    #[DataProvider('provideTokenHandlers')]
    public function testFirewallNamedLikeATokenHandler(string $name, array|bool $config)
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                $name => ['pattern' => '^/a', 'access_token' => ['token_handler' => [$name => $config]]],
                'api' => ['pattern' => '^/b', 'access_token' => ['token_handler' => [$name => $config]]],
            ],
        ]);
        $container->compile();

        foreach ([$name => '.security.access_token_handler.'.$name, 'api' => 'security.access_token_handler.api'] as $firewall => $handlerId) {
            $this->assertSame($handlerId, (string) $container->getDefinition('security.authenticator.access_token.'.$firewall)->getArgument(0));
            $this->assertFalse($container->getDefinition($handlerId)->isAbstract());
        }

        if ($container->hasDefinition('security.access_token_handler.oidc.command.generate')) {
            $calls = $container->getDefinition('security.access_token_handler.oidc.command.generate')->getMethodCalls();
            $this->assertSame(['oidc', 'api'], [$calls[0][1][0], $calls[1][1][0]]);
        }
    }

    public static function provideTokenHandlers(): iterable
    {
        yield ['oidc', ['algorithms' => ['ES256'], 'keyset' => '{"keys":[]}', 'audience' => 'app', 'issuers' => ['https://www.example.com']]];
        yield ['oidc_user_info', ['base_uri' => 'https://www.example.com/userinfo']];
        yield ['oauth2', true];
    }

    public function testConfigureCustomFirewallListener()
    {
        $container = $this->getRawContainer();
        /** @var SecurityExtension $extension */
        $extension = $container->getExtension('security');
        $extension->addAuthenticatorFactory(new TestFirewallListenerFactory());

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => [
                    'entry_point' => 'form_login',
                    'custom_listener' => true,
                ],
            ],
        ]);

        $container->compile();

        /** @var IteratorArgument $listenersIteratorArgument */
        $listenersIteratorArgument = $container->getDefinition('security.firewall.map.context.main')->getArgument(0);
        $firewallListeners = \array_map('strval', $listenersIteratorArgument->getValues());
        $this->assertContains('custom_firewall_listener_id', $firewallListeners);
    }

    public function testClearSiteDataLogoutListenerEnabled()
    {
        $container = $this->getRawContainer();

        $firewallId = 'logout_firewall';
        $container->loadFromExtension('security', [
            'firewalls' => [
                $firewallId => [
                    'logout' => [
                        'clear_site_data' => ['*'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->has('security.logout.listener.clear_site_data.'.$firewallId));
        $listenerArgument = $container->getDefinition('security.logout.listener.clear_site_data.'.$firewallId)->getArgument(0);
        $this->assertSame(['*'], $listenerArgument);
    }

    public function testClearSiteDataLogoutListenerDisabled()
    {
        $container = $this->getRawContainer();

        $firewallId = 'logout_firewall';
        $container->loadFromExtension('security', [
            'firewalls' => [
                $firewallId => [
                    'logout' => [
                        'clear_site_data' => [],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->has('security.logout.listener.clear_site_data.'.$firewallId));
    }

    public function testNothingDoneWithEmptyConfiguration()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The SecurityBundle is enabled but is not configured. Please define your settings for the "security" config section.');

        $container->compile();
    }

    public function testCustomHasherWithMigrateFrom()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'password_hashers' => [
                'legacy' => 'md5',
                TestUserChecker::class => [
                    'id' => 'App\Security\CustomHasher',
                    'migrate_from' => 'legacy',
                ],
            ],
            'firewalls' => ['main' => [
                'entry_point' => 'form_login', 'http_basic' => true]],
        ]);

        $container->compile();

        $hashersMap = $container->getDefinition('security.password_hasher_factory')->getArgument(0);

        $this->assertArrayHasKey(TestUserChecker::class, $hashersMap);
        $this->assertEquals($hashersMap[TestUserChecker::class], [
            'instance' => new Reference('App\Security\CustomHasher'),
            'migrate_from' => ['legacy'],
        ]);

        $legacyAlias = \sprintf('%s $%s', PasswordHasherInterface::class, 'legacy');
        $this->assertTrue($container->hasAlias($legacyAlias));
        $definition = $container->getDefinition((string) $container->getAlias($legacyAlias));
        $this->assertSame(PasswordHasherInterface::class, $definition->getClass());

        $this->assertFalse($container->hasAlias(\sprintf('%s $%s', PasswordHasherInterface::class, 'symfonyBundleSecurityBundleTestsDependencyInjectionTestUserChecker')));
        $this->assertFalse($container->hasAlias(\sprintf('.%s $%s', PasswordHasherInterface::class, TestUserChecker::class)));
    }

    public function testAuthenticatorsDecoration()
    {
        $container = $this->getRawContainer();
        $container->setParameter('kernel.debug', true);
        $container->getCompilerPassConfig()->setOptimizationPasses([
            new ResolveChildDefinitionsPass(),
            new DecoratorServicePass(),
            new ResolveReferencesToAliasesPass(),
        ]);

        $container->register(TestAuthenticator::class);
        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['custom_authenticator' => TestAuthenticator::class]],
        ]);
        $container->compile();

        /** @var Reference[] $managerAuthenticators */
        $managerAuthenticators = $container->getDefinition('security.authenticator.manager.main')->getArgument(0);
        $this->assertCount(1, $managerAuthenticators);
        $this->assertSame('debug.'.TestAuthenticator::class, (string) reset($managerAuthenticators), 'AuthenticatorManager must be injected traceable authenticators in debug mode.');

        $this->assertTrue($container->hasDefinition(TestAuthenticator::class), 'Original authenticator must still exist in the container so it can be used outside of the AuthenticatorManager’s context.');

        $securityHelperAuthenticatorLocator = $container->getDefinition($container->getDefinition('security.helper')->getArgument(1)['main']);
        $this->assertArrayHasKey(TestAuthenticator::class, $authenticatorMap = $securityHelperAuthenticatorLocator->getArgument(0), 'When programmatically authenticating a user, authenticators’ name must be their original ID.');
        $this->assertSame(TestAuthenticator::class, (string) $authenticatorMap[TestAuthenticator::class]->getValues()[0], 'When programmatically authenticating a user, original authenticators must be used.');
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

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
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
    public function checkPreAuth(UserInterface $user): void
    {
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}

class TestFirewallListenerFactory implements AuthenticatorFactoryInterface, FirewallListenerFactoryInterface
{
    public function createListeners(ContainerBuilder $container, string $firewallName, array $config): array
    {
        $container->register('custom_firewall_listener_id', \stdClass::class);

        return ['custom_firewall_listener_id'];
    }

    public function createAuthenticator(ContainerBuilder $container, string $firewallName, array $config, string $userProviderId): string
    {
        return 'test_authenticator_id';
    }

    public function getPriority(): int
    {
        return 0;
    }

    public function getKey(): string
    {
        return 'custom_listener';
    }

    public function addConfiguration(NodeDefinition $builder): void
    {
    }
}
