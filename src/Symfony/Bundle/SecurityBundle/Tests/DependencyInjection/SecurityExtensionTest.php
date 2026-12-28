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

use Jose\Component\Core\JWK;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\AuthenticatorFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\FirewallListenerFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\UserProvider\UserProviderFactoryInterface;
use Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension;
use Symfony\Bundle\SecurityBundle\Routing\SecurityRouteLoader;
use Symfony\Bundle\SecurityBundle\Security\FirewallContext;
use Symfony\Bundle\SecurityBundle\Security\TestBrowserAccessTokenAuthenticator;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Fixtures\UserProviderFactory\CustomProviderFactory;
use Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Fixtures\UserProviderFactory\DummyProviderFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveReferencesToAliasesPass;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\Form\Extension\PasswordHasher\PasswordHasherExtension;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\Ldap\Security\LdapAuthenticator;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Attribute\AsVoter;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\CallableVoter;
use Symfony\Component\Security\Core\Authorization\Voter\ExpressionVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordTokenManagerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserChecker;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\HttpBasicAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClient;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcSignatureVerifier;
use Symfony\Component\Security\Http\Authenticator\OidcLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\EntryPoint\FallbackAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\RedirectAuthenticationEntryPoint;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\EventListener\UserNotFoundPasswordCheckListener;
use Symfony\Component\Security\Http\Firewall;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretBasic;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretJwt;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretPost;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\NoClientAuthentication;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\PrivateKeyJwt;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\SelfSignedTlsClientAuth;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\TlsClientAuth;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Component\Security\Http\RememberMe\AbstractRememberMeHandler;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

class SecurityExtensionTest extends TestCase
{
    /**
     * A JSON-encoded private JWK, the shape the "private_key_jwt" client authentication takes
     * its key in.
     */
    private const OIDC_SIGNING_KEY = '{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}';

    #[TestWith([[], false])]
    #[TestWith([['normalize_backed_enum_attributes' => true], true])]
    public function testNormalizeBackedEnumAttributes(array $config, bool $expected)
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', $config + [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => ['main' => ['http_basic' => null]],
        ]);
        $container->compile();

        $this->assertSame($expected, $container->getDefinition('security.access.decision_manager')->getArgument(2));
        $this->assertSame($expected, $container->getDefinition('controller.is_granted_attribute_listener')->getArgument(3));
    }

    public function testNormalizeBackedEnumAttributesWithCustomAccessDecisionManager()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'normalize_backed_enum_attributes' => true,
            'access_decision_manager' => ['service' => 'foo'],
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => ['main' => ['http_basic' => null]],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"normalize_backed_enum_attributes" cannot be used with a custom "access_decision_manager.service".');

        $container->compile();
    }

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

    public function testExpressionLanguagesOfControllerAttributesAreTagged()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['security' => false]],
        ]);
        $container->compile();

        $this->assertSame([IsGranted::class => ['attribute']], $container->getDefinition('security.expression_language')->getTag('expression_language.compiled')[0]['attributes']);

        $expressionLanguage = new class extends ExpressionLanguage {
            public array $variables = [];

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                $this->variables = array_keys($values);

                return null;
            }
        };
        (new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static fn () => null, [], new Request(), HttpKernelInterface::MAIN_REQUEST))->evaluate(new Expression('true'), $expressionLanguage);

        $this->assertSame([['attributes' => [IsGranted::class => ['subject']], 'variables' => $expressionLanguage->variables]], $container->getDefinition('security.is_granted_attribute_expression_language')->getTag('expression_language.compiled'));
        $this->assertSame([['attributes' => [IsCsrfTokenValid::class => ['id']], 'variables' => $expressionLanguage->variables]], $container->getDefinition('security.is_csrf_token_valid_attribute_expression_language')->getTag('expression_language.compiled'));
    }

    public function testAccessControlExpressionsAreCompiled()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['security' => false]],
            'access_control' => [
                ['path' => '^/admin', 'allow_if' => 'is_granted("ROLE_ADMIN")'],
                ['path' => '^/api', 'allow_if' => 'request.isSecure()'],
            ],
        ]);
        $container->compile();

        $tags = $container->getDefinition('security.expression_language')->getTag('expression_language.compiled');
        $this->assertCount(1, $tags);
        $this->assertSame([IsGranted::class => ['attribute']], $tags[0]['attributes']);
        $this->assertSame(['is_granted("ROLE_ADMIN")', 'request.isSecure()'], $tags[0]['expressions']);
        $this->assertSame('security.access_control', $tags[0]['source']);

        $expressionLanguage = new class extends ExpressionLanguage {
            public array $variables = [];

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                $this->variables = array_keys($values);

                return true;
            }
        };
        (new ExpressionVoter($expressionLanguage, new AuthenticationTrustResolver(), $this->createStub(AuthorizationCheckerInterface::class)))->vote(new NullToken(), new Request(), [new Expression('true')]);

        $this->assertEqualsCanonicalizing($expressionLanguage->variables, $tags[0]['variables']);
    }

    public function testLdapUsersOnlyReachesTheLdapAuthenticator()
    {
        if (!property_exists(LdapAuthenticator::class, 'ldapUsersOnly')) {
            $this->markTestSkipped('symfony/ldap 8.2 is required.');
        }

        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => [
                    'form_login_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                        'ldap_users_only' => true,
                    ],
                ],
            ],
        ]);
        $container->compile();

        $this->assertTrue($this->getLdapUsersOnlyArgument($container, 'form_login_ldap'));
    }

    public function testLdapUsersOnlyIsSetPerAuthenticator()
    {
        if (!property_exists(LdapAuthenticator::class, 'ldapUsersOnly')) {
            $this->markTestSkipped('symfony/ldap 8.2 is required.');
        }

        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => [
                    'entry_point' => 'http_basic_ldap',
                    'form_login_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                        'ldap_users_only' => true,
                    ],
                    'http_basic_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                    ],
                ],
            ],
        ]);
        $container->compile();

        $this->assertTrue($this->getLdapUsersOnlyArgument($container, 'form_login_ldap'));
        $this->assertFalse($this->getLdapUsersOnlyArgument($container, 'http_basic_ldap'));
    }

    public function testLdapUsersOnlyIsRejectedWithoutAnLdapUserProvider()
    {
        if (!property_exists(LdapAuthenticator::class, 'ldapUsersOnly')) {
            $this->markTestSkipped('symfony/ldap 8.2 is required.');
        }

        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => [
                'main' => [
                    'form_login_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                        'ldap_users_only' => true,
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Using "ldap_users_only" on the "main" firewall requires a user provider that returns "Symfony\Component\Ldap\Security\LdapUser" instances, but none of the providers it uses does.');

        $container->compile();
    }

    public function testEntryPointPathIsWiredToTheFirewall()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['form_login' => true, 'http_basic' => true, 'entry_point_path' => 'app_login']],
        ]);
        $container->compile();

        $entryPointId = 'security.authentication.redirect_entry_point.main';
        $this->assertSame(RedirectAuthenticationEntryPoint::class, $container->getDefinition($entryPointId)->getClass());
        $this->assertSame('app_login', $container->getDefinition($entryPointId)->getArgument(1));
        $this->assertSame($entryPointId, (string) $container->getDefinition('security.exception_listener.main')->getArgument(4));
        $this->assertSame($entryPointId, $container->getDefinition('security.firewall.map.config.main')->getArgument(7));
    }

    public function testEntryPointPathIsWiredToAFirewallWithoutAuthenticators()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['entry_point_path' => '/login']],
        ]);
        $container->compile();

        $this->assertSame('security.authentication.redirect_entry_point.main', (string) $container->getDefinition('security.exception_listener.main')->getArgument(4));
    }

    public function testReAuthenticationEntryPointIsWiredToTheExceptionListener()
    {
        $container = $this->getRawContainer();
        $container->register('app.confirm_password', \stdClass::class);
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['form_login' => true, 're_authentication_entry_point' => 'app.confirm_password']],
        ]);
        $container->compile();

        $this->assertSame('app.confirm_password', (string) $container->getDefinition('security.exception_listener.main')->getArgument(9));
    }

    public function testReAuthenticationEntryPointAcceptsAnAuthenticatorKey()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['form_login' => true, 'http_basic' => true, 'entry_point' => 'http_basic', 're_authentication_entry_point' => 'form_login']],
        ]);
        $container->compile();

        $this->assertSame('security.authenticator.form_login.main', (string) $container->getDefinition('security.exception_listener.main')->getArgument(9));
    }

    public function testTheFirewallAliasIsDeprecated()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['form_login' => true]],
        ]);
        $container->compile();

        $this->assertTrue($container->getAlias(Firewall::class)->isDeprecated());
    }

    public function testTheAuthenticationLifetimesArePassedToTheTrustResolver()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'recent_authentication_lifetime' => 600,
            'very_recent_authentication_lifetime' => 60,
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['form_login' => true]],
        ]);
        $container->compile();

        $this->assertSame(600, $container->getParameter('security.recent_authentication_lifetime'));
        $this->assertSame(60, $container->getParameter('security.very_recent_authentication_lifetime'));
        $this->assertSame('%security.recent_authentication_lifetime%', $container->getDefinition('security.authentication.trust_resolver')->getArgument(0));
        $this->assertSame('%security.very_recent_authentication_lifetime%', $container->getDefinition('security.authentication.trust_resolver')->getArgument(1));
    }

    #[DataProvider('provideRecentAuthenticationLifetimeOptions')]
    public function testRecentAuthenticationLifetimesMustBePositive(string $option)
    {
        $this->expectException(InvalidConfigurationException::class);

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            $option => 0,
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['form_login' => true]],
        ]);
        $container->compile();
    }

    public static function provideRecentAuthenticationLifetimeOptions(): iterable
    {
        yield ['recent_authentication_lifetime'];
        yield ['very_recent_authentication_lifetime'];
    }

    public function testReAuthenticationEntryPointIsRefusedOnAStatelessFirewall()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
            ],
            'firewalls' => [
                'api' => [
                    'stateless' => true,
                    'http_basic' => true,
                    're_authentication_entry_point' => 'http_basic',
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "re_authentication_entry_point" option cannot be used on the stateless firewall "api"');

        $container->compile();
    }

    public function testLdapUsersOnlyIsAcceptedWithAnLdapLegInAChainProvider()
    {
        if (!property_exists(LdapAuthenticator::class, 'ldapUsersOnly')) {
            $this->markTestSkipped('symfony/ldap 8.2 is required.');
        }

        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => [
                'local' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
                'directory' => ['ldap' => ['service' => 'Symfony\\Component\\Ldap\\Ldap', 'base_dn' => 'dc=example,dc=com']],
                'chain' => ['chain' => ['providers' => ['local', 'directory']]],
            ],
            'firewalls' => [
                'main' => [
                    'provider' => 'chain',
                    'form_login_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                        'ldap_users_only' => true,
                    ],
                ],
            ],
        ]);
        $container->compile();

        $this->assertTrue($this->getLdapUsersOnlyArgument($container, 'form_login_ldap'));
    }

    public function testLdapUsersOnlyDefaultsToCheckingEveryUser()
    {
        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['id' => 'foo']],
            'firewalls' => [
                'main' => ['form_login_ldap' => ['service' => 'Symfony\\Component\\Ldap\\Ldap']],
            ],
        ]);
        $container->compile();

        $this->assertFalse($this->getLdapUsersOnlyArgument($container, 'form_login_ldap'));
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
        $this->expectExceptionMessage('Unrecognized option "some_other" under "security.providers.my_app_provider". Available options are "chain", "custom", "id", "ldap", "memory", "oidc".');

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

    public function testCallableVotersAreRegisteredFromTheirAttributes()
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

        $container->register('app.post_rules', TestPostRules::class)->setAutoconfigured(true);
        $container->register('app.can_delete_post', TestCanDeletePost::class)->setAutoconfigured(true);

        $container->compile();

        $voters = array_map('strval', $container->getDefinition('security.access.decision_manager')->getArgument(0)->getValues());
        $isPublished = array_search('.security.voter.app.post_rules.isPublished', $voters, true);
        $isAuthor = array_search('.security.voter.app.post_rules.isAuthor', $voters, true);

        $this->assertIsInt($isPublished);
        $this->assertIsInt($isAuthor);
        $this->assertLessThan($isAuthor, $isPublished, 'The priority of the attribute orders the voters.');
        $this->assertContains('.security.voter.app.can_delete_post.__invoke', $voters);

        $this->assertSame(CallableVoter::class, $container->getDefinition('.security.voter.app.post_rules.isAuthor')->getClass());
        $this->assertSame(['subject', 'token'], $container->getDefinition('.security.voter.app.post_rules.isAuthor')->getArgument(1));
        $this->assertSame(['POST_VIEW', 'POST_EDIT'], $container->getDefinition('.security.voter.app.post_rules.isAuthor')->getArgument(2));
        $this->assertSame(CallableVoter::class, $container->getDefinition('.security.voter.app.post_rules.isPublished')->getClass());
        $this->assertSame(['POST_EDIT'], $container->getDefinition('.security.voter.app.post_rules.isPublished')->getArgument(2));
        $this->assertNull($container->getDefinition('.security.voter.app.can_delete_post.__invoke')->getArgument(3));
    }

    public function testCallableVotersAreNotRegisteredAgainByTheDecoratorOfTheirService()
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

        $container->register('app.post_rules', TestPostRules::class)->setAutoconfigured(true);
        $container->register('app.logged_post_rules', TestLoggedPostRules::class)
            ->setAutoconfigured(true)
            ->setDecoratedService('app.post_rules')
            ->setArguments([new Reference('.inner')]);

        $container->compile();

        $voters = array_map('strval', $container->getDefinition('security.access.decision_manager')->getArgument(0)->getValues());

        $this->assertContains('.security.voter.app.post_rules.isAuthor', $voters);
        $this->assertContains('.security.voter.app.post_rules.isPublished', $voters);
        $this->assertSame([], preg_grep('/^\.security\.voter\.app\.logged_post_rules\./', $voters));
    }

    #[DataProvider('provideVotersMarkedWithAsVoter')]
    public function testAsVoterCannotBeUsedOnAServiceThatIsAlreadyAVoter(string $class)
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

        $container->register('app.voter', $class)->setAutoconfigured(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Cannot use "#[AsVoter]" on "%s": the service "app.voter" is already a voter. To set its priority, use "#[AsTaggedItem]".', $class));

        $container->compile();
    }

    public static function provideVotersMarkedWithAsVoter(): iterable
    {
        yield 'on the class' => [TestVoterMarkedWithAsVoter::class];
        yield 'on a method' => [TestVoterWithAMethodMarkedWithAsVoter::class];
    }

    public function testCsrfTokenManagersAreRegisteredForTheirTokenId()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'custom_manager' => [
                    'http_basic' => null,
                    'logout' => ['csrf_token_manager' => 'app.csrf_token_manager'],
                ],
                'default_manager' => [
                    'http_basic' => null,
                    'logout' => ['enable_csrf' => true, 'csrf_token_id' => 'other_logout'],
                ],
                'no_csrf' => [
                    'http_basic' => null,
                    'logout' => true,
                ],
            ],
        ]);

        $container->compile();

        $this->assertEquals(
            ['logout' => new ServiceClosureArgument(new Reference('app.csrf_token_manager'))],
            $container->getDefinition('security.csrf_token_manager_locator')->getArgument(0)
        );
    }

    public function testTheDelegatingCsrfTokenManagerIsRemovedWhenNoFirewallNeedsIt()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'some_firewall' => [
                    'http_basic' => null,
                    'logout' => ['enable_csrf' => true],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.delegating_csrf_token_manager'));
        $this->assertFalse($container->hasDefinition('security.csrf_token_manager_locator'));
    }

    public function testTwoFirewallsCannotMapTheSameTokenIdToDifferentCsrfTokenManagers()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'first' => [
                    'http_basic' => null,
                    'logout' => ['csrf_token_manager' => 'app.csrf_token_manager'],
                ],
                'second' => [
                    'http_basic' => null,
                    'logout' => ['csrf_token_manager' => 'app.other_csrf_token_manager'],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "second" firewall configures a "csrf_token_manager" for the "logout" token id, but another firewall already configured a different one. Give them distinct "csrf_token_id" values.');

        $container->compile();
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

    public function testSwitchUserCsrfTokenManagersAreRegisteredForTheirTokenId()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'custom_manager' => [
                    'http_basic' => null,
                    'switch_user' => ['csrf_token_manager' => 'app.csrf_token_manager'],
                ],
                'default_manager' => [
                    'http_basic' => null,
                    'switch_user' => ['enable_csrf' => true, 'csrf_token_id' => 'other_switch_user'],
                ],
                'no_csrf' => [
                    'http_basic' => null,
                    'switch_user' => true,
                ],
            ],
        ]);

        $container->compile();

        $this->assertEquals(
            ['switch_user' => new ServiceClosureArgument(new Reference('app.csrf_token_manager'))],
            $container->getDefinition('security.csrf_token_manager_locator')->getArgument(0)
        );
    }

    public function testSwitchUserAndLogoutCannotMapTheSameTokenIdToDifferentCsrfTokenManagers()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],

            'firewalls' => [
                'main' => [
                    'http_basic' => null,
                    'logout' => ['csrf_token_id' => 'shared', 'csrf_token_manager' => 'app.csrf_token_manager'],
                    'switch_user' => ['csrf_token_id' => 'shared', 'csrf_token_manager' => 'app.other_csrf_token_manager'],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "main" firewall configures a "csrf_token_manager" for the "shared" token id, but another firewall already configured a different one. Give them distinct "csrf_token_id" values.');

        $container->compile();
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

        $this->assertFalse($container->hasDefinition('security.cache_warmer.expression'));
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
        yield 'Invalid configuration with request_attributes' => [['request_attributes' => ['_route' => 'foo_route']]];
        yield 'Invalid configuration with route' => [['route' => 'foo_route']];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testRegisterAccessControlWithRequestMatcherAndAttributesThrowsInvalidException()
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
                ['request_matcher' => $requestMatcherId, 'attributes' => ['_route' => 'foo_route']],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "request_matcher" option should not be specified alongside other options. Consider integrating your constraints inside your RequestMatcher directly.');

        $container->compile();
    }

    public function testAccessControlRuleIsGrantedAcceptsEnvVar()
    {
        $container = $this->getRawContainer();
        $container->setParameter('env(ADMIN_ROLE)', 'ROLE_ADMIN');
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
                ['path' => '^/admin', 'is_granted' => '%env(ADMIN_ROLE)%'],
            ],
        ]);

        $container->getCompilerPassConfig()->setOptimizationPasses([new ValidateEnvPlaceholdersPass(), new ResolveChildDefinitionsPass()]);
        $container->compile();

        [, [, $attributes]] = $container->getDefinition('security.access_map')->getMethodCalls()[0];
        $this->assertSame(['ROLE_ADMIN'], $container->resolveEnvPlaceholders($attributes, true));
    }

    public function testRegisterAccessControlWithSpecifiedRequestAttributes()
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
                ['request_attributes' => ['_route' => 'foo_route']],
            ],
        ]);

        $container->compile();

        $calls = $container->getDefinition('security.access_map')->getMethodCalls();
        $this->assertCount(1, $calls);

        [[$method, [$requestMatcher]]] = $calls;
        $this->assertSame('add', $method);

        [$matchers] = $container->getDefinition((string) $requestMatcher)->getArguments();
        $this->assertCount(1, $matchers);

        [$attributesRequestMatcher] = $matchers;
        $this->assertSame(['_route' => 'foo_route'], $container->getDefinition((string) $attributesRequestMatcher)->getArgument(0));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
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

    public function testRegisterAccessControlWithSpecifiedRequestAttributesThrowsException()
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
                ['route' => 'anything', 'request_attributes' => ['_route' => 'foo_route']],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "route" option should not be specified alongside "request_attributes._route" option. Use just one of the options.');

        $container->compile();
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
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

    public function testRegisterAccessControlWithIsGranted()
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
                ['path' => '^/admin', 'is_granted' => 'ROLE_ADMIN'],
            ],
        ]);

        $container->compile();

        $calls = $container->getDefinition('security.access_map')->getMethodCalls();
        $this->assertCount(1, $calls);

        [[$method, [$requestMatcher, $attributes]]] = $calls;
        $this->assertSame('add', $method);
        $this->assertInstanceOf(Reference::class, $requestMatcher);
        $this->assertSame(['ROLE_ADMIN'], $attributes);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testRegisterAccessControlWithRoleAndAttributesMergedWithRoute()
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
                ['role' => 'ROLE_ADMIN', 'attributes' => ['_controller' => 'AdminController::index'], 'route' => 'admin'],
            ],
        ]);

        $container->compile();

        $calls = $container->getDefinition('security.access_map')->getMethodCalls();
        $this->assertCount(1, $calls);

        [[$method, [$requestMatcher, $attributes]]] = $calls;
        $this->assertSame('add', $method);
        $this->assertSame(['ROLE_ADMIN'], $attributes);

        [$matchers] = $container->getDefinition((string) $requestMatcher)->getArguments();
        $this->assertCount(1, $matchers);

        [$attributesRequestMatcher] = $matchers;
        $this->assertSame(['_controller' => 'AdminController::index', '_route' => 'admin'], $container->getDefinition((string) $attributesRequestMatcher)->getArgument(0));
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
                ['path' => '^/admin', 'is_granted' => 'ROLE_ADMIN', 'methods' => ['GET']],
                ['path' => '^/upload', 'is_granted' => 'ROLE_USER', 'methods' => ['POST']],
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
                ['ips' => $ips, 'path' => '/somewhere', 'is_granted' => 'IS_AUTHENTICATED_FULLY'],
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
        $this->assertSame(['very'], $handler->getArgument(2));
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
        $this->assertCount(6, array_filter(array_keys($hasher->getArguments()), 'is_int'));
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
                ['path' => '/admin', 'is_granted' => 'ROLE_ADMIN'],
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
                ['path' => '^/', 'is_granted' => 'ROLE_USER'],
            ],
        ]);

        $container->compile();

        $this->assertTrue(true, 'extension throws an InvalidConfigurationException if there is one more more empty access control items');
    }

    #[DataProvider('provideAccessTokenEntryPointFirewalls')]
    public function testAccessTokenIsAFallbackEntryPoint(array $firewall, string $expectedEntryPoint)
    {
        $container = $this->getRawContainer();
        $container->register('token_handler', \stdClass::class);
        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'main' => $firewall + ['access_token' => ['token_handler' => 'token_handler']],
            ],
        ]);

        $container->compile();

        $this->assertSame($expectedEntryPoint, $container->getDefinition('security.firewall.map.config.main')->getArgument(7));
    }

    public static function provideAccessTokenEntryPointFirewalls(): iterable
    {
        // the only entry point of the firewall, so a request carrying no token gets the
        // RFC 6750 challenge instead of a bare 401
        yield 'alone' => [[], 'security.authenticator.access_token.main'];
        // an entry point that starts an actual authentication always wins, so that giving
        // one to the access token authenticator never changes what an existing firewall does
        yield 'next to http_basic' => [['http_basic' => true], 'security.authenticator.http_basic.main'];
        yield 'next to form_login' => [['form_login' => true], 'security.authenticator.form_login.main'];
        // and it can still be asked for explicitly
        yield 'explicitly configured' => [['http_basic' => true, 'entry_point' => 'access_token'], 'security.authenticator.access_token.main'];
    }

    public function testStatelessAccessTokenFirewallReadsTheUserOfTheTestClientInTestMode()
    {
        $container = $this->getRawContainer();
        $container->register('test.client', \stdClass::class);
        $container->register('token_handler', \stdClass::class);
        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'main' => ['stateless' => true, 'access_token' => ['token_handler' => 'token_handler']],
            ],
        ]);

        $container->compile();

        $definition = $container->getDefinition('security.authenticator.access_token.test_browser.main');
        $this->assertSame(TestBrowserAccessTokenAuthenticator::class, $definition->getClass());
        $this->assertSame(['security.authenticator.access_token.main', null, 0], $definition->getDecoratedService());
        $this->assertEquals([new Reference('security.authenticator.access_token.test_browser.main.inner'), 'main', new Reference('foo')], $definition->getArguments());
    }

    #[DataProvider('provideFirewallsNotReadingTheUserOfTheTestClient')]
    public function testFirewallDoesNotReadTheUserOfTheTestClient(bool $stateless, bool $testMode)
    {
        $container = $this->getRawContainer();
        if ($testMode) {
            $container->register('test.client', \stdClass::class);
        }
        $container->register('token_handler', \stdClass::class);
        $container->loadFromExtension('security', [
            'providers' => [
                'default' => ['id' => 'foo'],
            ],
            'firewalls' => [
                'main' => ['stateless' => $stateless, 'access_token' => ['token_handler' => 'token_handler']],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.authenticator.access_token.test_browser.main'));
    }

    public static function provideFirewallsNotReadingTheUserOfTheTestClient(): iterable
    {
        yield 'stateless outside test mode' => [true, false];
        // the test client stores its token in the session of a stateful firewall
        yield 'stateful in test mode' => [false, true];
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
        $container->register('first_fallback_entry_point', TestFallbackEntryPointAuthenticator::class);
        $container->register('second_fallback_entry_point', TestFallbackEntryPointAuthenticator::class);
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

        // a fallback entry point stands in only for a firewall declaring no other one, so two of
        // them leave the firewall as ambiguous as two entry points that start an authentication
        yield [
            ['custom_authenticators' => ['first_fallback_entry_point', 'second_fallback_entry_point']],
            '/Because you have multiple authenticators in firewall "main", you need to set the "entry_point" key to one of your authenticators \("first_fallback_entry_point", "second_fallback_entry_point"\) or a service ID implementing/',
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

        $this->assertTrue($container->getDefinition('security.listener.login_throttling.api')->getArgument(3));
        $this->assertFalse($container->getDefinition('security.listener.login_throttling.main')->getArgument(3));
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
        yield ['oidc', ['algorithms' => ['ES256'], 'keyset' => '{"keys":[]}', 'audience' => 'app', 'issuers' => ['https://www.example.com'], 'enforce_at_jwt_type' => true]];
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

    public function testUserCheckerOnRefreshRegistersAListenerForTheUserCheckerOfTheFirewall()
    {
        $container = $this->getRawContainer();

        $container->register('app.user_checker', InMemoryUserChecker::class);
        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => ['user_checker' => 'app.user_checker', 'user_checker_on_refresh' => true],
            ],
        ]);

        $container->compile();

        $listener = $container->getDefinition('security.listener.user_checker_on_refresh.main');

        $this->assertSame('security.user_checker.main', (string) $listener->getArgument(0));
        $this->assertSame('app.user_checker', (string) $container->getAlias('security.user_checker.main'));
        $this->assertSame(
            [['dispatcher' => 'security.event_dispatcher.main', 'event' => CheckRefreshedUserEvent::class]],
            $listener->getTag('kernel.event_listener'),
        );
    }

    public function testNoUserCheckerOnRefreshListenerByDefault()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.listener.user_checker_on_refresh.main'));
    }

    public function testUserCheckerOnRefreshRequiresAStatefulFirewall()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => ['stateless' => true, 'user_checker_on_refresh' => true],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "user_checker_on_refresh" option of the "main" firewall requires a stateful firewall');

        $container->compile();
    }

    public function testUserNotFoundPasswordCheckListenerIsRegisteredPerFirewall()
    {
        $container = $this->getRawContainer();
        $container->getExtension('security')->addUserProviderFactory(new TestEntityProviderFactory());

        $container->loadFromExtension('security', [
            'providers' => [
                'admins' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
                'customers' => ['entity' => ['class' => 'App\Entity\Customer']],
            ],
            'firewalls' => [
                'admin' => ['pattern' => '^/admin', 'provider' => 'admins', 'http_basic' => true],
                'main' => ['provider' => 'customers', 'http_basic' => true],
            ],
        ]);

        $container->compile();

        foreach (['admin' => InMemoryUser::class, 'main' => 'App\Entity\Customer'] as $firewallName => $userClass) {
            $listener = $container->getDefinition('security.listener.user_not_found_password_check.'.$firewallName);

            $this->assertSame(UserNotFoundPasswordCheckListener::class, $listener->getClass());
            $this->assertEquals(new Reference('security.password_hasher_factory'), $listener->getArgument(0));
            $this->assertSame($userClass, $listener->getArgument(1));
            $this->assertSame([['dispatcher' => 'security.event_dispatcher.'.$firewallName]], $listener->getTag('kernel.event_subscriber'));
        }
    }

    #[DataProvider('provideUserClassesOfTheDefaultProvider')]
    public function testUserNotFoundPasswordCheckListenerUsesTheUserClassOfTheDefaultProvider(array $providers, array $firewall, string $expectedUserClass)
    {
        $container = $this->getRawContainer();
        $container->getExtension('security')->addUserProviderFactory(new TestEntityProviderFactory());

        $container->loadFromExtension('security', [
            'providers' => $providers,
            'firewalls' => ['main' => $firewall],
        ]);

        $container->compile();

        $this->assertSame($expectedUserClass, $container->getDefinition('security.listener.user_not_found_password_check.main')->getArgument(1));
    }

    public static function provideUserClassesOfTheDefaultProvider(): iterable
    {
        yield 'memory' => [
            ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            ['http_basic' => true],
            InMemoryUser::class,
        ];

        yield 'entity' => [
            ['default' => ['entity' => ['class' => 'App\Entity\Customer']]],
            ['http_basic' => true],
            'App\Entity\Customer',
        ];

        yield 'id' => [
            ['default' => ['id' => 'app.user_provider']],
            ['http_basic' => true],
            PasswordAuthenticatedUserInterface::class,
        ];

        yield 'chain' => [
            [
                'default' => ['chain' => ['providers' => ['users', 'customers']]],
                'users' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
                'customers' => ['entity' => ['class' => 'App\Entity\Customer']],
            ],
            ['provider' => 'default', 'http_basic' => true],
            InMemoryUser::class,
        ];

        yield 'chain starting with a provider of unknown class' => [
            [
                'default' => ['chain' => ['providers' => ['ids', 'customers']]],
                'ids' => ['id' => 'app.user_provider'],
                'customers' => ['entity' => ['class' => 'App\Entity\Customer']],
            ],
            ['provider' => 'default', 'http_basic' => true],
            'App\Entity\Customer',
        ];

        yield 'chain of providers of unknown class' => [
            [
                'default' => ['chain' => ['providers' => ['ids']]],
                'ids' => ['id' => 'app.user_provider'],
            ],
            ['provider' => 'default', 'http_basic' => true],
            PasswordAuthenticatedUserInterface::class,
        ];

        yield 'no default provider' => [
            [
                'users' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
                'customers' => ['entity' => ['class' => 'App\Entity\Customer']],
            ],
            ['http_basic' => ['provider' => 'users']],
            PasswordAuthenticatedUserInterface::class,
        ];
    }

    #[TestWith(['none', true])]
    #[TestWith(['account_status', true])]
    #[TestWith(['all', false])]
    public function testUserNotFoundPasswordCheckListenerIsRegisteredUnlessAllSecurityErrorsAreExposed(string $exposeSecurityErrors, bool $registered)
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'expose_security_errors' => $exposeSecurityErrors,
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);

        $container->compile();

        $this->assertSame($registered, $container->hasDefinition('security.listener.user_not_found_password_check.main'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testLdapUsersOnlyHashesThePasswordOfLdapLogins(bool $ldapUsersOnly)
    {
        if (!property_exists(LdapAuthenticator::class, 'ldapUsersOnly')) {
            $this->markTestSkipped('symfony/ldap 8.2 is required.');
        }

        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => [
                'directory' => ['ldap' => ['service' => 'Symfony\\Component\\Ldap\\Ldap', 'base_dn' => 'dc=example,dc=com']],
                'local' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
                'chain' => ['chain' => ['providers' => ['directory', 'local']]],
            ],
            'firewalls' => [
                'main' => [
                    'provider' => 'chain',
                    'form_login_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                        'ldap_users_only' => $ldapUsersOnly,
                    ],
                ],
            ],
        ]);
        $container->compile();

        $userNotFoundListener = $container->getDefinition('security.listener.user_not_found_password_check.main');
        $this->assertSame(InMemoryUser::class, $userNotFoundListener->getArgument(1));
        $this->assertSame($ldapUsersOnly, $userNotFoundListener->getArgument(2));
        $this->assertSame($ldapUsersOnly, $container->getDefinition('security.listener.user_checker.main')->getArgument(2));

        $ldapListener = $container->getDefinition('security.listener.form_login_ldap.main');
        if ($ldapUsersOnly) {
            $this->assertEquals([new Reference('security.ldap_locator'), new Reference('security.password_hasher_factory'), InMemoryUser::class], $ldapListener->getArguments());
        } else {
            $this->assertEquals([new Reference('security.ldap_locator')], $ldapListener->getArguments());
        }
    }

    public function testLdapUsersOnlyHashesThePasswordInEveryLdapListenerOfTheFirewall()
    {
        if (!property_exists(LdapAuthenticator::class, 'ldapUsersOnly')) {
            $this->markTestSkipped('symfony/ldap 8.2 is required.');
        }

        $container = $this->getRawContainer();
        $container->register('Symfony\\Component\\Ldap\\Ldap', Ldap::class)->addTag('ldap');
        $container->loadFromExtension('security', [
            'providers' => [
                'directory' => ['ldap' => ['service' => 'Symfony\\Component\\Ldap\\Ldap', 'base_dn' => 'dc=example,dc=com']],
                'local' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]],
                'chain' => ['chain' => ['providers' => ['directory', 'local']]],
            ],
            'firewalls' => [
                'main' => [
                    'provider' => 'chain',
                    'entry_point' => 'http_basic_ldap',
                    'form_login_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                        'ldap_users_only' => true,
                    ],
                    'http_basic_ldap' => [
                        'service' => 'Symfony\\Component\\Ldap\\Ldap',
                    ],
                ],
            ],
        ]);
        $container->compile();

        // the first LDAP listener of the firewall checks the passports of all its LDAP authenticators
        $arguments = [new Reference('security.ldap_locator'), new Reference('security.password_hasher_factory'), InMemoryUser::class];
        $this->assertEquals($arguments, $container->getDefinition('security.listener.form_login_ldap.main')->getArguments());
        $this->assertEquals($arguments, $container->getDefinition('security.listener.http_basic_ldap.main')->getArguments());
    }

    #[TestWith(['none', true])]
    #[TestWith(['account_status', false])]
    #[TestWith(['all', false])]
    public function testUserCheckerListenerHashesPasswordsUnlessAccountStatusErrorsAreExposed(string $exposeSecurityErrors, bool $hashes)
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'expose_security_errors' => $exposeSecurityErrors,
            'providers' => ['default' => ['memory' => ['users' => ['bob' => ['password' => 'x']]]]],
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);

        $container->compile();

        $hasherFactory = $hashes ? new Reference('security.password_hasher_factory') : null;
        $this->assertEquals($hasherFactory, $container->getDefinition('security.listener.user_checker.main')->getArgument(1));
    }

    /**
     * A stateful firewall stores the token in the session, so the cookie alone would stand for an
     * access token nobody has to sign for any more.
     */
    public function testDpopRequiresAStatelessFirewall()
    {
        $container = $this->getRawContainer();
        $container->register('token_handler', \stdClass::class);

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => ['access_token' => ['token_handler' => 'token_handler', 'dpop' => true]],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "dpop" option of the "access_token" authenticator requires the "main" firewall to be stateless');

        $container->compile();
    }

    public function testDpopOnAStatelessFirewallIsAccepted()
    {
        $container = $this->getRawContainer();
        $container->register('token_handler', \stdClass::class);

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => ['stateless' => true, 'access_token' => ['token_handler' => 'token_handler', 'dpop' => true]],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.sender_constraint.dpop.main'));
    }

    public function testOidcLoginRegistersTheTokenRefreshListenerAfterTheContextListener()
    {
        // the listener renews the tokens the context listener just restored from the
        // session, so it is worthless anywhere before it
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => 'app.client_authentication',
                        'refresh_access_token' => true,
                    ],
                ],
            ],
        ]);

        $container->compile();

        /** @var IteratorArgument $listenersIteratorArgument */
        $listenersIteratorArgument = $container->getDefinition('security.firewall.map.context.main')->getArgument(0);
        $firewallListeners = \array_map('strval', $listenersIteratorArgument->getValues());

        $this->assertContains('security.authenticator.oidc_login.token_refresh_listener.main', $firewallListeners);
        $this->assertGreaterThan(
            array_search('security.context_listener.0', $firewallListeners, true),
            array_search('security.authenticator.oidc_login.token_refresh_listener.main', $firewallListeners, true),
        );
    }

    public function testOidcLoginRegistersNoTokenRefreshListenerByDefault()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => 'app.client_authentication',
                    ],
                ],
            ],
        ]);

        $container->compile();

        /** @var IteratorArgument $listenersIteratorArgument */
        $listenersIteratorArgument = $container->getDefinition('security.firewall.map.context.main')->getArgument(0);
        $firewallListeners = \array_map('strval', $listenersIteratorArgument->getValues());

        $this->assertNotContains('security.authenticator.oidc_login.token_refresh_listener.main', $firewallListeners);
    }

    public function testDisableLogoutTarget()
    {
        $container = $this->getRawContainer();

        $container->loadFromExtension('security', [
            'firewalls' => [
                'main' => [
                    'logout' => [
                        'target' => null,
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.logout.listener.default.main'));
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

    #[DataProvider('provideFrameworkConfigsEnablingTest')]
    public function testHashersUseTheLowestCostsWhenFrameworkTestIsEnabled(array $frameworkConfigs)
    {
        $hashers = $this->getPasswordHashersMap($frameworkConfigs, [
            'App\User' => 'auto',
            'App\Admin' => 'bcrypt',
            'App\Legacy' => ['algorithm' => 'bcrypt', 'cost' => 12],
        ]);

        $this->assertSame(['auto', 4, 10, 3], [$hashers['App\User']['algorithm'], $hashers['App\User']['cost'], $hashers['App\User']['memory_cost'], $hashers['App\User']['time_cost']]);
        $this->assertSame([3, 10 << 10, 4, \PASSWORD_BCRYPT], $hashers['App\Admin']['arguments']);
        $this->assertSame([3, 10 << 10, 12, \PASSWORD_BCRYPT], $hashers['App\Legacy']['arguments']);
    }

    public static function provideFrameworkConfigsEnablingTest(): iterable
    {
        yield 'true' => [[['test' => true]]];
        yield 'null' => [[['test' => null]]];
        yield 'parameter' => [[['test' => '%app.test%']]];
        yield 'last one wins' => [[['test' => false], ['test' => true], ['secret' => 's3cr3t']]];
    }

    #[DataProvider('provideFrameworkConfigsNotEnablingTest')]
    public function testHashersKeepTheirDefaultCostsWhenFrameworkTestIsNotEnabled(array $frameworkConfigs)
    {
        $hashers = $this->getPasswordHashersMap($frameworkConfigs, [
            'App\User' => 'auto',
            'App\Admin' => 'bcrypt',
        ]);

        $this->assertSame(['auto', null, null, null], [$hashers['App\User']['algorithm'], $hashers['App\User']['cost'], $hashers['App\User']['memory_cost'], $hashers['App\User']['time_cost']]);
        $this->assertSame([null, null, null, \PASSWORD_BCRYPT], $hashers['App\Admin']['arguments']);
    }

    public static function provideFrameworkConfigsNotEnablingTest(): iterable
    {
        yield 'unset' => [[['secret' => 's3cr3t']]];
        yield 'false' => [[['test' => false]]];
        yield 'last one wins' => [[['test' => true], ['test' => false]]];
        yield 'undefined env var' => [[['test' => '%env(bool:UNDEFINED_FRAMEWORK_TEST)%']]];
    }

    #[TestWith(['true', 4])]
    #[TestWith(['false', null])]
    public function testFrameworkTestSetByAnEnvVarDrivesTheHasherCosts(string $env, ?int $cost)
    {
        $_ENV['FRAMEWORK_TEST'] = $env;

        try {
            $hashers = $this->getPasswordHashersMap([['test' => '%env(bool:FRAMEWORK_TEST)%']], ['App\User' => 'bcrypt']);
        } finally {
            unset($_ENV['FRAMEWORK_TEST']);
        }

        $this->assertSame($cost, $hashers['App\User']['arguments'][2]);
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

    #[DataProvider('provideServicesOnlyNeededToAuthenticate')]
    public function testServicesOnlyNeededToAuthenticateAreLazy(array $authenticator, string $serviceId)
    {
        $container = $this->getRawContainer();
        $container->register('cache.app', \stdClass::class);
        $container->register('app.token_provider', \stdClass::class);
        $container->register('app.success_handler', \stdClass::class);
        $container->register('app.failure_handler', \stdClass::class);
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => null]],
            'firewalls' => ['main' => $authenticator],
        ]);

        $container->compile();

        $this->assertTrue($container->getDefinition($serviceId)->isLazy());
    }

    public static function provideServicesOnlyNeededToAuthenticate(): iterable
    {
        yield 'remember-me handler' => [['remember_me' => ['secret' => 'key']], 'security.authenticator.remember_me_handler.main'];
        yield 'persistent remember-me handler' => [['remember_me' => ['secret' => 'key', 'token_provider' => 'app.token_provider']], 'security.authenticator.remember_me_handler.main'];
        yield 'login link handler' => [['login_link' => ['check_route' => 'login_check', 'signature_properties' => ['id']]], 'security.authenticator.login_link_handler.main'];
        yield 'custom success handler' => [['form_login' => ['success_handler' => 'app.success_handler']], 'security.authentication.success_handler.main.form_login'];
        yield 'custom failure handler' => [['form_login' => ['failure_handler' => 'app.failure_handler']], 'security.authentication.failure_handler.main.form_login'];
    }

    public function testOidcLoginAcceptsEnvironmentVariables()
    {
        // "provider_uri" carries a validator, so declaring it ->cannotBeEmpty() would make
        // the Config component reject environment variables on it altogether. The scheme of
        // the resolved value is checked at runtime by OidcDiscovery instead.
        $container = $this->getRawContainer();
        // the pass that validates configuration against env placeholders is an
        // optimization pass, which getRawContainer() replaces: put it back, otherwise
        // the env vars are simply skipped and this test guards nothing
        $container->getCompilerPassConfig()->setOptimizationPasses([
            new ValidateEnvPlaceholdersPass(),
            new ResolveChildDefinitionsPass(),
        ]);
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => '%env(OIDC_PROVIDER_URI)%',
                        'client_id' => '%env(OIDC_CLIENT_ID)%',
                        'client_authentication' => 'app.client_authentication',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertTrue($container->hasDefinition('security.authenticator.oidc_login.main'));
    }

    public function testFirewallOptionsResolveEnvVars()
    {
        $container = $this->getRawContainer();
        $container->setParameter('env(SECURITY_FLAG)', '0');
        $container->setParameter('env(SECURITY_USER_CHECKER)', 'security.user_checker');
        $container->loadFromExtension('security', [
            'firewalls' => [
                'disabled' => ['security' => '%env(bool:SECURITY_FLAG)%'],
                'main' => [
                    'stateless' => '%env(bool:SECURITY_FLAG)%',
                    'lazy' => '%env(bool:SECURITY_FLAG)%',
                    'user_checker' => '%env(SECURITY_USER_CHECKER)%',
                    'user_checker_on_refresh' => '%env(bool:SECURITY_FLAG)%',
                    'http_basic' => true,
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.authenticator.manager.disabled'));
        $this->assertTrue($container->hasDefinition('security.listener.session.main'));
        $this->assertFalse($container->hasDefinition('security.listener.user_checker_on_refresh.main'));
        $this->assertSame('security.user_checker', (string) $container->getAlias('security.user_checker.main'));
        $this->assertSame(FirewallContext::class, $container->getDefinition('security.firewall.map.context.main')->getClass());
    }

    public function testSecurityErrorLevelResolvesEnvVars()
    {
        $container = $this->getRawContainer();
        $container->setParameter('env(SECURITY_ERROR_LEVEL)', 'all');
        $container->loadFromExtension('security', [
            'expose_security_errors' => '%env(SECURITY_ERROR_LEVEL)%',
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.listener.user_not_found_password_check.main'));
    }

    #[DataProvider('provideOidcDiscoveryEnvironmentVariables')]
    public function testOidcLoginResolvesDiscoveryEnvironmentVariables(string $uri, ?string $expectedUrl)
    {
        $container = $this->getRawContainer();
        $container->getCompilerPassConfig()->setOptimizationPasses([
            new ValidateEnvPlaceholdersPass(),
            new ResolveChildDefinitionsPass(),
        ]);
        $container->register('app.oidc_client', MockHttpClient::class);
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com/tenant',
                        'discovery_uri' => '%env(SYMFONY_TEST_OIDC_DISCOVERY_URI)%',
                        'client_id' => 'app',
                        'client_authentication' => 'none',
                        'http_client' => 'app.oidc_client',
                    ],
                ],
            ],
        ]);
        $container->compile();

        $definition = $container->getDefinition('security.authenticator.oidc_login.discovery.main');
        $this->assertEquals(new Reference('app.oidc_client'), $definition->getArgument(0));
        $this->assertSame('https://provider.example.com/tenant', $definition->getArgument(3));
        $requested = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requested): JsonMockResponse {
            $requested = $url;

            return new JsonMockResponse([
                'issuer' => 'https://provider.example.com/tenant',
                'authorization_endpoint' => 'https://provider.example.com/authorize',
                'token_endpoint' => 'https://provider.example.com/token',
                'userinfo_endpoint' => 'https://provider.example.com/userinfo',
            ]);
        });
        $previous = $_ENV['SYMFONY_TEST_OIDC_DISCOVERY_URI'] ?? null;
        $_ENV['SYMFONY_TEST_OIDC_DISCOVERY_URI'] = $uri;
        try {
            $resolvedUri = $container->resolveEnvPlaceholders($definition->getArgument(2), true);
        } finally {
            if (null === $previous) {
                unset($_ENV['SYMFONY_TEST_OIDC_DISCOVERY_URI']);
            } else {
                $_ENV['SYMFONY_TEST_OIDC_DISCOVERY_URI'] = $previous;
            }
        }
        $discovery = new OidcDiscovery($httpClient, new ArrayAdapter(), $resolvedUri, $definition->getArgument(3), 3600, null, $definition->getArgument(6), $definition->getArgument(7));

        if (null === $expectedUrl) {
            $this->expectException(AuthenticationException::class);
            $this->expectExceptionMessage('must use HTTPS');

            try {
                $discovery->getIssuer();
            } finally {
                $this->assertSame(0, $httpClient->getRequestsCount());
            }
        } else {
            $this->assertSame('https://provider.example.com/tenant', $discovery->getIssuer());
            $this->assertSame($expectedUrl, $requested);
        }
    }

    public static function provideOidcDiscoveryEnvironmentVariables(): iterable
    {
        yield 'HTTPS' => ['https://metadata.example.com/config', 'https://metadata.example.com/config'];
        yield 'loopback HTTP' => ['http://[::1]:8080/config', 'http://[::1]:8080/config'];
        yield 'empty' => ['', 'https://provider.example.com/tenant/.well-known/openid-configuration'];
        yield 'remote HTTP' => ['http://provider.internal/config', null];
    }

    public function testOidcLoginUsesTheFirewallUserProvider()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => [
                'oidc' => ['oidc' => null],
                'in_memory' => ['memory' => null],
            ],
            'firewalls' => [
                'main' => [
                    'provider' => 'oidc',
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => 'app.client_authentication',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $authenticator = $container->getDefinition('security.authenticator.oidc_login.main');
        $this->assertSame('security.user.provider.concrete.oidc', (string) $authenticator->getArgument(1));
    }

    public function testOidcLoginVerifiesTheIdTokenSignature()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => 'app.client_authentication',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $verifier = $container->getDefinition('security.authenticator.oidc_login.signature_verifier.main');
        $this->assertSame(OidcSignatureVerifier::class, $verifier->getClass());
        $this->assertSame(['RS256'], $verifier->getArgument(3));
        $this->assertSame('security.authenticator.oidc_login.signature_verifier.main', (string) $container->getDefinition('security.authenticator.oidc_login.main')->getArgument(10));
    }

    public function testOidcLoginCanSkipTheIdTokenSignatureVerification()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => 'app.client_authentication',
                        'id_token_signature' => ['required' => false],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.authenticator.oidc_login.signature_verifier.main'));
        $this->assertNull($container->getDefinition('security.authenticator.oidc_login.main')->getArgument(10));
    }

    public function testOidcLoginSupportsAPublicClient()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => 'security.oauth2.client_authentication.none',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $client = $container->getDefinition('security.authenticator.oidc_login.client.main');
        $this->assertSame(OidcClient::class, $client->getClass());
        $this->assertSame(NoClientAuthentication::class, $container->getDefinition('security.oauth2.client_authentication.none')->getClass());
    }

    /**
     * The assertion methods are wired end to end: the JSON-encoded key becomes a JWK built by
     * a definition of its own, which the client authentication takes as its first argument.
     */
    public function testOidcLoginBuildsThePrivateKeyJwtClientAuthentication()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['private_key_jwt' => ['key' => self::OIDC_SIGNING_KEY, 'algorithm' => 'ES256']],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $clientAuthentication = $container->getDefinition('security.authenticator.oidc_login.client_authentication.main');
        $this->assertSame(PrivateKeyJwt::class, $clientAuthentication->getClass());
        $this->assertSame('ES256', $clientAuthentication->getArgument(1));
        $this->assertSame(60, $clientAuthentication->getArgument(2));
        $this->assertEquals(new Reference('clock'), $clientAuthentication->getArgument(3));

        $signingKey = $clientAuthentication->getArgument(0);
        $this->assertSame([JWK::class, 'createFromJson'], $signingKey->getFactory());
        $this->assertSame(self::OIDC_SIGNING_KEY, $signingKey->getArgument(0));
    }

    public function testOidcLoginBuildsTheClientSecretJwtClientAuthentication()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_jwt' => 'a-client-secret-of-thirty-two-by'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $clientAuthentication = $container->getDefinition('security.authenticator.oidc_login.client_authentication.main');
        $this->assertSame(ClientSecretJwt::class, $clientAuthentication->getClass());
        $this->assertSame('a-client-secret-of-thirty-two-by', $clientAuthentication->getArgument(0));
        $this->assertSame('HS256', $clientAuthentication->getArgument(1));
        $this->assertSame(60, $clientAuthentication->getArgument(2));
    }

    public function testOidcLoginBuildsTheTlsClientAuthClientAuthentication()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_certificate' => ['certificate' => '/certs/client.pem', 'key' => '/certs/client.key'],
                        'client_authentication' => ['tls_client_auth' => true],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $client = $container->getDefinition('security.authenticator.oidc_login.client.main');
        $this->assertSame(TlsClientAuth::class, $container->findDefinition((string) $client->getArgument(3))->getClass());
        $this->assertSame(
            ['local_cert' => '/certs/client.pem', 'local_pk' => '/certs/client.key', 'passphrase' => null],
            $client->getArgument(4),
        );
    }

    public function testOidcLoginBuildsTheSelfSignedTlsClientAuthClientAuthentication()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_certificate' => '/certs/self-signed.pem',
                        'client_authentication' => 'self_signed_tls_client_auth',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $client = $container->getDefinition('security.authenticator.oidc_login.client.main');
        $this->assertSame(SelfSignedTlsClientAuth::class, $container->findDefinition((string) $client->getArgument(3))->getClass());
        $this->assertSame(['local_cert' => '/certs/self-signed.pem', 'local_pk' => null, 'passphrase' => null], $client->getArgument(4));
    }

    public function testOidcLoginCarriesAClientCertificateBesideAnotherAuthenticationMethod()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_certificate' => '/certs/client.pem',
                        'client_authentication' => ['client_secret_basic' => 'my-client-secret'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $client = $container->getDefinition('security.authenticator.oidc_login.client.main');
        $this->assertSame(ClientSecretBasic::class, $container->findDefinition((string) $client->getArgument(3))->getClass());
        $this->assertSame(['local_cert' => '/certs/client.pem', 'local_pk' => null, 'passphrase' => null], $client->getArgument(4), 'the certificate rides on the requests whatever the client authenticates with');
    }

    public function testRouteLoaderIsAlwaysRegistered()
    {
        // the "security.yaml" routing recipe imports this loader unconditionally, so it
        // must exist even when no firewall declares a route
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['default' => ['memory' => null]],
            'firewalls' => ['main' => ['form_login' => null]],
        ]);

        $container->compile();

        $loader = $container->getDefinition('security.route_loader');
        $this->assertSame(SecurityRouteLoader::class, $loader->getClass());
        $this->assertArrayHasKey('routing.route_loader', $loader->getTags());
    }

    public function testOidcLoginCallsTheProviderWithTheDefaultHttpClient()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame('http_client', (string) $container->getDefinition('security.authenticator.oidc_login.discovery.main')->getArgument(0));
        $this->assertSame('http_client', (string) $container->getDefinition('security.authenticator.oidc_login.client.main')->getArgument(0));
        $this->assertSame('http_client', (string) $container->getDefinition('security.authenticator.oidc_login.signature_verifier.main')->getArgument(2));
    }

    public function testOidcLoginCachesTheDocumentsOfTheProviderInTheDiscoveryPool()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame('cache.security.discovery', (string) $container->getDefinition('security.authenticator.oidc_login.discovery.main')->getArgument(1));
        $this->assertSame('cache.security.discovery', (string) $container->getDefinition('security.authenticator.oidc_login.signature_verifier.main')->getArgument(1));
    }

    public function testTheCachePoolsDeriveFromTheAppPoolAndAreClearedBetweenTests()
    {
        $container = $this->getRawContainer();
        $container->getExtension('security')->load([[
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                    ],
                ],
            ],
        ]], $container);

        foreach (['cache.security.discovery', 'cache.security'] as $id) {
            $pool = $container->getDefinition($id);
            $this->assertSame('cache.app', $pool->getParent(), $id);
            $this->assertSame([
                'cache.pool' => [[]],
                'kernel.test_state' => [['method' => 'clear']],
                'container.remove_if_missing' => [['service' => 'cache.app']],
            ], $pool->getTags(), $id);
        }
    }

    public function testOidcLoginCallsTheProviderWithTheConfiguredHttpClient()
    {
        $container = $this->getRawContainer();
        $container->register('oidc.http_client', MockHttpClient::class);
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'http_client' => 'oidc.http_client',
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame('oidc.http_client', (string) $container->getDefinition('security.authenticator.oidc_login.discovery.main')->getArgument(0));
        $this->assertSame('oidc.http_client', (string) $container->getDefinition('security.authenticator.oidc_login.client.main')->getArgument(0));
        $this->assertSame('oidc.http_client', (string) $container->getDefinition('security.authenticator.oidc_login.signature_verifier.main')->getArgument(2));
    }

    public function testOidcLoginOfAFirewallNamedClient()
    {
        $oidcLogin = [
            'provider_uri' => 'https://provider.example.com',
            'client_id' => 'my-client-id',
            'client_authentication' => ['client_secret_post' => 'my-client-secret'],
        ];

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'client' => ['pattern' => '^/client', 'oidc_login' => $oidcLogin + ['check_path' => '/client/callback', 'start_path' => '/client/start']],
                'main' => ['oidc_login' => $oidcLogin],
            ],
        ]);

        $container->compile();

        $this->assertSame(OidcLoginAuthenticator::class, $container->getDefinition('security.authenticator.oidc_login.client')->getClass());
        $this->assertSame(OidcClient::class, $container->getDefinition('security.authenticator.oidc_login.client.client')->getClass());
        $this->assertSame(OidcClient::class, $container->getDefinition('security.authenticator.oidc_login.client.main')->getClass());
    }

    public function testResetPasswordIsDisabledByDefault()
    {
        $container = $this->getResetPasswordContainer(null);

        $this->assertFalse($container->has(ResetPasswordTokenManagerInterface::class));
        $this->assertFalse($container->has('security.reset_password.token_manager'));
    }

    public function testResetPasswordUsesTheOnlyUserProviderAndTheDefaultConnection()
    {
        $container = $this->getResetPasswordContainer(true);

        $this->assertSame('security.reset_password.token_manager.default', (string) $container->getAlias(ResetPasswordTokenManagerInterface::class));

        $manager = $container->getDefinition('security.reset_password.token_manager.default');
        $this->assertSame('security.user.provider.concrete.customers', (string) $manager->getArgument(0));
        $this->assertSame('security.reset_password.doctrine_storage.default', (string) $manager->getArgument(1));
        $this->assertSame('security.reset_password.signature_hasher.default', (string) $manager->getArgument(2));
        $this->assertSame(3600, $manager->getArgument(3));
        $this->assertSame(60, $manager->getArgument(4));

        $signatureHasher = $container->getDefinition('security.reset_password.signature_hasher.default');
        $this->assertSame(['%kernel.secret%'], $signatureHasher->getArgument(2));
        $this->assertSame('reset_password', $signatureHasher->getArgument(6));

        $storage = $container->getDefinition('security.reset_password.doctrine_storage.default');
        $this->assertSame(DoctrineResetPasswordRequestStorage::class, $storage->getClass());
        $this->assertSame('database_connection', (string) $storage->getArgument(0));
        $this->assertSame('default', $storage->getArgument(1));

        $listener = $container->getDefinition('security.reset_password.doctrine_schema_listener');
        $this->assertSame(['security.reset_password.doctrine_storage.default'], array_map('strval', $listener->getArgument(0)->getValues()));
        $this->assertSame([['event' => 'postGenerateSchema']], $listener->getTag('doctrine.event_listener'));
    }

    public function testResetPasswordOptions()
    {
        $container = $this->getResetPasswordContainer([
            'provider' => 'back_office',
            'storage' => 'app.reset_password_storage',
            'lifetime' => 600,
            'throttle_limit' => 120,
            'secret' => ['new', 'old'],
        ], ['customers' => ['id' => 'foo'], 'back-office' => ['id' => 'bar']]);

        $manager = $container->getDefinition('security.reset_password.token_manager.default');
        $this->assertSame('security.user.provider.concrete.back-office', (string) $manager->getArgument(0));
        $this->assertSame('app.reset_password_storage', (string) $manager->getArgument(1));
        $this->assertSame(600, $manager->getArgument(3));
        $this->assertSame(120, $manager->getArgument(4));
        $this->assertSame(['new', 'old'], $container->getDefinition('security.reset_password.signature_hasher.default')->getArgument(2));
    }

    public function testResetPasswordNamedManagersHaveTheirOwnOptions()
    {
        $container = $this->getResetPasswordContainer([
            'provider' => 'customers',
            'throttle_limit' => 120,
            'signature_properties' => ['email'],
            'secret' => 'customers-secret',
            'named_managers' => [
                'back-office' => ['provider' => 'admins', 'lifetime' => 900],
                'partners' => ['provider' => 'customers', 'storage' => 'app.reset_password_storage', 'secret' => 'partners-secret'],
            ],
        ], ['customers' => ['id' => 'foo'], 'admins' => ['id' => 'bar']]);

        $this->assertSame('security.reset_password.token_manager.default', (string) $container->getAlias(ResetPasswordTokenManagerInterface::class));
        $this->assertSame('security.reset_password.token_manager.back-office', (string) $container->getAlias(ResetPasswordTokenManagerInterface::class.' $backOfficeResetPasswordTokenManager'));
        $this->assertSame('security.reset_password.token_manager.back-office', (string) $container->getAlias('.'.ResetPasswordTokenManagerInterface::class.' $back-office'));

        $manager = $container->getDefinition('security.reset_password.token_manager.back-office');
        $this->assertSame('security.user.provider.concrete.admins', (string) $manager->getArgument(0));
        $this->assertSame('security.reset_password.doctrine_storage.back-office', (string) $manager->getArgument(1));
        $this->assertSame('security.reset_password.signature_hasher.back-office', (string) $manager->getArgument(2));
        $this->assertSame(900, $manager->getArgument(3));
        $this->assertSame(60, $manager->getArgument(4));

        $signatureHasher = $container->getDefinition('security.reset_password.signature_hasher.back-office');
        $this->assertSame(['password'], $signatureHasher->getArgument(1));
        $this->assertSame(['%kernel.secret%'], $signatureHasher->getArgument(2));
        $this->assertSame('reset_password:back-office', $signatureHasher->getArgument(6));

        $this->assertSame(['customers-secret'], $container->getDefinition('security.reset_password.signature_hasher.default')->getArgument(2));
        $this->assertSame(['partners-secret'], $container->getDefinition('security.reset_password.signature_hasher.partners')->getArgument(2));

        $this->assertSame('back-office', $container->getDefinition('security.reset_password.doctrine_storage.back-office')->getArgument(1));
        $this->assertSame('app.reset_password_storage', (string) $container->getDefinition('security.reset_password.token_manager.partners')->getArgument(1));

        $listener = $container->getDefinition('security.reset_password.doctrine_schema_listener');
        $this->assertSame(['security.reset_password.doctrine_storage.default', 'security.reset_password.doctrine_storage.back-office', 'app.reset_password_storage'], array_map('strval', $listener->getArgument(0)->getValues()));
    }

    public function testResetPasswordRejectsANamedManagerCalledDefault()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "security.reset_password.named_managers": "default" is a reserved name.');

        $this->getResetPasswordContainer(['named_managers' => ['default' => null]]);
    }

    #[TestWith([[], ['password']])]
    #[TestWith([['email'], ['password', 'email']])]
    #[TestWith([['email', 'password'], ['password', 'email']])]
    public function testResetPasswordTokensAlwaysDependOnThePassword(array $signatureProperties, array $expected)
    {
        $container = $this->getResetPasswordContainer($signatureProperties ? ['signature_properties' => $signatureProperties] : true);

        $this->assertSame($expected, $container->getDefinition('security.reset_password.signature_hasher.default')->getArgument(1));
    }

    public function testResetPasswordRequiresAUserProvider()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "security.reset_password" option requires a user provider, configure one under "security.providers".');

        $this->getResetPasswordContainer(true, []);
    }

    #[TestWith([true, 'security.reset_password'])]
    #[TestWith([['provider' => 'customers', 'named_managers' => ['partners' => null]], 'security.reset_password.named_managers.partners'])]
    public function testResetPasswordRequiresAnExplicitProviderWhenThereAreSeveral(array|bool $resetPassword, string $path)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('Set the "%s.provider" option to one of the configured user providers: "customers", "admins".', $path));

        $this->getResetPasswordContainer($resetPassword, ['customers' => ['id' => 'foo'], 'admins' => ['id' => 'bar']]);
    }

    #[TestWith([['provider' => 'admins'], 'security.reset_password'])]
    #[TestWith([['named_managers' => ['partners' => ['provider' => 'admins']]], 'security.reset_password.named_managers.partners'])]
    public function testResetPasswordRejectsAnUnknownProvider(array $resetPassword, string $path)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('Invalid "%s.provider" option: user provider "admins" not found.', $path));

        $this->getResetPasswordContainer($resetPassword);
    }

    #[RunInSeparateProcess]
    #[TestWith([true, 'security.reset_password'])]
    #[TestWith([['storage' => 'app.reset_password_storage', 'named_managers' => ['partners' => null]], 'security.reset_password.named_managers.partners'])]
    public function testResetPasswordRequiresTheDoctrineBridgeOrACustomStorage(array|bool $resetPassword, string $path)
    {
        ClassExistsMock::register(SecurityExtension::class);
        ClassExistsMock::withMockedClasses([DoctrineResetPasswordRequestStorage::class => false]);

        $container = $this->getResetPasswordContainer(['storage' => 'app.reset_password_storage']);

        $this->assertSame('app.reset_password_storage', (string) $container->getDefinition('security.reset_password.token_manager.default')->getArgument(1));
        $this->assertFalse($container->hasDefinition('security.reset_password.doctrine_storage'));
        $this->assertFalse($container->hasDefinition('security.reset_password.doctrine_schema_listener'));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('The "%s" option stores its data with Doctrine by default. Try running "composer require symfony/doctrine-bridge:^8.3", or set the "storage" option to a service that implements "%s".', $path, ResetPasswordRequestStorageInterface::class));

        $this->getResetPasswordContainer($resetPassword);
    }

    private function getResetPasswordContainer(array|bool|null $resetPassword, array $providers = ['customers' => ['id' => 'foo']]): ContainerBuilder
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'firewalls' => ['main' => ['lazy' => true]],
        ] + ($providers ? ['providers' => $providers] : []) + (null !== $resetPassword ? ['reset_password' => $resetPassword] : []));
        $container->compile();

        return $container;
    }

    private function getLdapUsersOnlyArgument(ContainerBuilder $container, string $key): bool
    {
        return $container->getDefinition('security.authenticator.'.$key.'.main')->getArguments()['$ldapUsersOnly'] ?? false;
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

        // the service the "client_authentication" option of the oidc_login tests points at
        $container->register('app.client_authentication', ClientSecretPost::class)->setArguments(['my-client-secret']);

        return $container;
    }

    protected function getContainer()
    {
        $container = $this->getRawContainer();
        $container->compile();

        return $container;
    }

    public function testOidcLoginBackChannelLogoutIsNotWiredUnlessItIsEnabled()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.authenticator.oidc_login.backchannel_logout.main'));
        $this->assertFalse($container->hasDefinition('security.authenticator.oidc_login.backchannel_logout_listener.main'));
        $this->assertSame([], $container->getParameter('security.oidc_login.backchannel_logout_paths'));
    }

    public function testOidcLoginBackChannelLogoutDeclaresItsEndpointAndRefusesTheSessionsThatEnded()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'backchannel_logout' => ['enabled' => true, 'path' => '/oidc/logout-token'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame(['main' => '/oidc/logout-token'], $container->getParameter('security.oidc_login.backchannel_logout_paths'));

        $backChannelLogout = $container->getDefinition('security.authenticator.oidc_login.backchannel_logout.main');
        $this->assertSame('security.authenticator.oidc_login.signature_verifier.main', (string) $backChannelLogout->getArgument(0));
        $this->assertSame('my-client-id', $backChannelLogout->getArgument(3));
        $this->assertSame('security.authenticator.oidc_login.ended_sessions.main', (string) $backChannelLogout->getArgument(4));

        $endedSessions = $container->getDefinition('security.authenticator.oidc_login.ended_sessions.main');
        $this->assertSame('cache.security', (string) $endedSessions->getArgument(0));
        $this->assertSame('main', $endedSessions->getArgument(1));
        $this->assertSame(86400, $endedSessions->getArgument(2));

        $listener = $container->getDefinition('security.authenticator.oidc_login.backchannel_logout_listener.main');
        $this->assertSame('security.authenticator.oidc_login.ended_sessions.main', (string) $listener->getArgument(0));
        $this->assertSame(
            [['event' => CheckRefreshedUserEvent::class]],
            $listener->getTag('kernel.event_listener'),
            'on the global dispatcher, so that the login is refused on every firewall sharing the context it was made in',
        );
    }

    public function testOidcLoginBackChannelLogoutTakesTheCachePoolOfTheApplication()
    {
        $container = $this->getRawContainer();
        $container->register('app.shared_cache', \stdClass::class);
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'backchannel_logout' => ['enabled' => true, 'cache' => 'app.shared_cache'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame('app.shared_cache', (string) $container->getDefinition('security.authenticator.oidc_login.ended_sessions.main')->getArgument(0));
    }

    public function testOidcLoginBackChannelLogoutRemembersAnEndedSessionForTheConfiguredLifetime()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'backchannel_logout' => ['enabled' => true, 'lifetime' => 604800],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertSame(604800, $container->getDefinition('security.authenticator.oidc_login.ended_sessions.main')->getArgument(2));
    }

    public function testOidcLoginBackChannelLogoutNeedsTheSignatureOfTheProvider()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'id_token_signature' => ['required' => false],
                        'backchannel_logout' => ['enabled' => true],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The OIDC "backchannel_logout" option cannot be enabled while "id_token_signature.required" is false');

        $container->compile();
    }

    /**
     * A stateless firewall restores no token, so the listener acting on a recorded end never runs.
     */
    public function testOidcLoginBackChannelLogoutRequiresAStatefulFirewall()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'stateless' => true,
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'backchannel_logout' => true,
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The OIDC "backchannel_logout" option of the "main" firewall requires a stateful firewall');

        $container->compile();
    }

    public function testOidcLoginOnAStatelessFirewallWithoutBackChannelLogoutIsAllowed()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'stateless' => true,
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                    ],
                ],
            ],
        ]);

        $container->compile();

        $this->assertFalse($container->hasDefinition('security.authenticator.oidc_login.backchannel_logout_listener.main'));
    }

    public function testOidcLoginBackChannelLogoutPathMustBeAPath()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'providers' => ['oidc' => ['oidc' => null]],
            'firewalls' => [
                'main' => [
                    'oidc_login' => [
                        'provider_uri' => 'https://provider.example.com',
                        'client_id' => 'my-client-id',
                        'client_authentication' => ['client_secret_post' => 'my-client-secret'],
                        'backchannel_logout' => ['enabled' => true, 'path' => 'oidc/logout-token'],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The OIDC "backchannel_logout.path" option must be a path starting with "/".');

        $container->compile();
    }

    public function testNamedTokenHandlersCanBeSharedAcrossFirewallsWithTheirOwnAudienceAndDefaultResourceAudience()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => [
                'oidc' => [
                    'oidc' => [
                        'discovery' => [
                            'base_uri' => 'https://accounts.example.com/',
                            'check_issuer' => true,
                        ],
                        'issuers' => ['https://accounts.example.com'],
                        'claim' => 'email',
                        'enforce_at_jwt_type' => true,
                    ],
                ],
            ],
            'firewalls' => [
                'api' => [
                    'pattern' => '^/api/',
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => [
                            'id' => 'oidc',
                            'audience' => 'showcase-api',
                        ],
                        'resource_metadata' => [
                            'scopes_supported' => ['proposals:write'],
                        ],
                    ],
                ],
                'mcp' => [
                    'pattern' => '^/mcp$',
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => 'oidc',
                        'resource_metadata' => [
                            'resource' => 'https://example.com/mcp',
                            'scopes_supported' => ['proposals:write', 'proposals:review'],
                        ],
                    ],
                ],
            ],
        ]);
        $container->compile();

        $this->assertSame('showcase-api', $container->getDefinition('security.access_token_handler.api')->getArgument(2));
        $this->assertSame('https://example.com/mcp', $container->getDefinition('security.access_token_handler.mcp')->getArgument(2));

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0);
        $this->assertSame(['https://accounts.example.com'], $metadata['api']['authorization_servers']);
        $this->assertSame(['https://accounts.example.com'], $metadata['mcp']['authorization_servers']);
        $this->assertSame('https://example.com/mcp', $metadata['mcp']['resource']);
    }

    public function testNamedTokenHandlerWithDpopRejectsHandlersReadingNothingOfTheToken()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => [
                'corporate_cas' => [
                    'cas' => ['validation_url' => 'https://www.example.com/cas/validate'],
                ],
            ],
            'firewalls' => [
                'api' => [
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => 'corporate_cas',
                        'dpop' => true,
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "dpop" option of the "api" firewall cannot be used with the "cas" token handler');

        $container->compile();
    }

    #[DataProvider('provideNamedTokenHandlersWithoutAudienceSupport')]
    public function testNamedTokenHandlerRejectsAudienceOnHandlersThatDoNotCheckIt(array|string $handlerConfig)
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => [
                'shared' => $handlerConfig,
            ],
            'firewalls' => [
                'api' => [
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => [
                            'id' => 'shared',
                            'audience' => 'showcase-api',
                        ],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "audience" option of the "api" firewall cannot be used with the "shared" token handler: only the "oidc" and "oauth2" token handlers check an audience.');

        $container->compile();
    }

    public static function provideNamedTokenHandlersWithoutAudienceSupport(): iterable
    {
        yield 'cas' => [['cas' => ['validation_url' => 'https://www.example.com/cas/validate']]];
        yield 'oidc_user_info' => [['oidc_user_info' => ['base_uri' => 'https://www.example.com/userinfo', 'client' => 'oidc.client']]];
        yield 'service id' => ['custom_token_handler_service'];
    }

    public function testSettingAudienceOnAnUnknownTokenHandlerServiceIsRejected()
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'firewalls' => [
                'api' => [
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => [
                            'id' => 'custom_token_handler_service',
                            'audience' => 'showcase-api',
                        ],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid firewall "api": token handler "custom_token_handler_service" is not defined in "security.token_handlers", and a custom token handler service cannot configure an "audience".');

        $container->compile();
    }

    #[DataProvider('provideReusableTokenHandlersWithAnAudience')]
    public function testReusableTokenHandlerCannotSetAnAudience(array $handlerConfig)
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => [
                'shared' => $handlerConfig,
            ],
            'firewalls' => [
                'api' => [
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => 'shared',
                        'resource_metadata' => ['resource' => 'https://example.com/api'],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "audience" option cannot be set on a reusable token handler, because it would then win over the "resource" of every firewall referencing it.');

        $container->compile();
    }

    public static function provideReusableTokenHandlersWithAnAudience(): iterable
    {
        yield 'oidc' => [['oidc' => ['keyset' => '{"keys":[]}', 'issuers' => ['https://accounts.example.com'], 'enforce_at_jwt_type' => true, 'audience' => 'showcase-api']]];
        yield 'oauth2' => [['oauth2' => ['audience' => 'showcase-api']]];
    }

    #[DataProvider('provideNamedTokenHandlersRequiringAnAudience')]
    public function testNamedTokenHandlerRequiresAudienceWhenNotSetOnTheFirewallOrResourceMetadata(array $handlerConfig, string $expectedMessage)
    {
        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => ['shared' => $handlerConfig],
            'firewalls' => [
                'api' => [
                    'stateless' => true,
                    'access_token' => [
                        'token_handler' => 'shared',
                        'resource_metadata' => ['resource' => '/api'],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $container->compile();
    }

    public static function provideNamedTokenHandlersRequiringAnAudience(): iterable
    {
        yield 'oidc' => [
            ['oidc' => ['keyset' => '{"keys":[]}', 'issuers' => ['https://accounts.example.com'], 'enforce_at_jwt_type' => true]],
            'Invalid firewall "api": You must set the "audience" of "token_handler" when the "resource" of "resource_metadata" is not a URL.',
        ];
        yield 'oauth2 with response_signature' => [
            ['oauth2' => ['http_client' => 'my.client', 'issuer' => 'https://accounts.example.com', 'response_signature' => ['enabled' => true, 'keyset' => '{"keys":[]}']]],
            'Invalid firewall "api": You must set the "audience" of "token_handler" when the "oauth2" token handler enables "response_signature": RFC 9701 §5 makes "aud" a mandatory claim of the response.',
        ];
    }

    public function testNamedTokenHandlersAreMatchedAsTheyAreWritten()
    {
        $handler = static fn (string $issuer): array => ['oidc' => ['keyset' => '{"keys":[]}', 'issuers' => [$issuer], 'enforce_at_jwt_type' => true]];

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => [
                'my-handler' => $handler('https://dash.example.com'),
                'my_handler' => $handler('https://underscore.example.com'),
            ],
            'firewalls' => [
                'dash' => [
                    'pattern' => '^/dash',
                    'stateless' => true,
                    'access_token' => ['token_handler' => ['id' => 'my-handler', 'audience' => 'showcase-api']],
                ],
                'underscore' => [
                    'pattern' => '^/underscore',
                    'stateless' => true,
                    'access_token' => ['token_handler' => ['id' => 'my_handler', 'audience' => 'showcase-api']],
                ],
            ],
        ]);
        $container->compile();

        $this->assertSame(['https://dash.example.com'], $container->getDefinition('security.access_token_handler.dash')->getArgument(3));
        $this->assertSame(['https://underscore.example.com'], $container->getDefinition('security.access_token_handler.underscore')->getArgument(3));
    }

    #[DataProvider('provideNamedTokenHandlersWithDiscovery')]
    public function testFirewallsReferencingTheSameTokenHandlerShareItsDiscoveryCacheEntries(array $handlerConfig, string $method, int $argument, string $expectedKey)
    {
        $firewall = static fn (string $path): array => [
            'pattern' => '^/'.$path,
            'stateless' => true,
            'access_token' => [
                'token_handler' => 'shared',
                'resource_metadata' => ['resource' => 'https://example.com/'.$path],
            ],
        ];

        $container = $this->getRawContainer();
        $container->loadFromExtension('security', [
            'token_handlers' => ['shared' => $handlerConfig],
            'firewalls' => ['foo' => $firewall('foo'), 'bar' => $firewall('bar')],
        ]);
        $container->compile();

        foreach (['foo', 'bar'] as $name) {
            $calls = array_column($container->getDefinition('security.access_token_handler.'.$name)->getMethodCalls(), 1, 0);
            $this->assertSame($expectedKey, $calls[$method][$argument]);
        }
    }

    public static function provideNamedTokenHandlersWithDiscovery(): iterable
    {
        yield 'oidc' => [['oidc' => ['discovery' => ['base_uri' => 'https://accounts.example.com/'], 'enforce_at_jwt_type' => true]], 'enableDiscovery', 2, 'security.token_handlers.shared.oidc_configuration'];
        yield 'oidc_user_info' => [['oidc_user_info' => ['base_uri' => 'https://accounts.example.com/', 'discovery' => ['cache' => ['id' => 'cache.app']]]], 'enableDiscovery', 1, 'security.token_handlers.shared.oidc_configuration'];
        yield 'oauth2' => [['oauth2' => ['issuer' => 'https://accounts.example.com', 'response_signature' => ['enabled' => true, 'discovery' => true]]], 'enableSignedResponseDiscovery', 2, 'security.token_handlers.shared.authorization_server_metadata'];
    }

    private function getPasswordHashersMap(array $frameworkConfigs, array $passwordHashers): array
    {
        $container = $this->getRawContainer();
        $container->setParameter('app.test', true);
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'framework';
            }
        });

        foreach ($frameworkConfigs as $config) {
            $container->loadFromExtension('framework', $config);
        }

        $container->loadFromExtension('security', [
            'password_hashers' => $passwordHashers,
            'firewalls' => ['main' => ['http_basic' => true]],
        ]);
        $container->compile();

        return $container->getDefinition('security.password_hasher_factory')->getArgument(0);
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

class TestFallbackEntryPointAuthenticator extends TestAuthenticator implements FallbackAuthenticationEntryPointInterface
{
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new Response('', 401);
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

class TestEntityProviderFactory implements UserProviderFactoryInterface
{
    public function create(ContainerBuilder $container, string $id, array $config): void
    {
        $container->register($id, UserProviderInterface::class);
    }

    public function getKey(): string
    {
        return 'entity';
    }

    public function addConfiguration(NodeDefinition $builder): void
    {
        $builder
            ->children()
                ->scalarNode('class')->isRequired()->end()
            ->end()
        ;
    }
}

class TestPostRules
{
    #[AsVoter(['POST_VIEW', 'POST_EDIT'])]
    public function isAuthor(\stdClass $post, TokenInterface $token): ?true
    {
        return true;
    }

    #[AsVoter('POST_EDIT', priority: 10)]
    public function isPublished(\stdClass $post): ?false
    {
        return null;
    }
}

class TestLoggedPostRules extends TestPostRules
{
    public function __construct(
        public TestPostRules $inner,
    ) {
    }
}

#[AsVoter('POST_DELETE')]
class TestCanDeletePost
{
    public function __invoke(): ?bool
    {
        return true;
    }
}

#[AsVoter('POST_EDIT')]
class TestVoterMarkedWithAsVoter implements VoterInterface
{
    public function __invoke(): ?true
    {
        return true;
    }

    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        return self::ACCESS_ABSTAIN;
    }
}

class TestVoterWithAMethodMarkedWithAsVoter implements VoterInterface
{
    #[AsVoter('POST_EDIT')]
    public function isAuthor(): ?true
    {
        return true;
    }

    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        return self::ACCESS_ABSTAIN;
    }
}
