<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\DependencyInjection\Security\Factory;

use Jose\Component\Core\AlgorithmManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Controller\ProtectedResourceMetadataController;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\AccessToken\CasTokenHandlerFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\AccessToken\OAuth2TokenHandlerFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\AccessToken\OidcTokenHandlerFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\AccessToken\OidcUserInfoTokenHandlerFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\AccessToken\ServiceTokenHandlerFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\AccessTokenFactory;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResettableServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServicesResetter;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcTokenGenerator;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcTokenHandler;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class AccessTokenFactoryTest extends TestCase
{
    public function testBasicServiceConfiguration()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => 'in_memory_token_handler_service_id',
            'success_handler' => 'success_handler_service_id',
            'failure_handler' => 'failure_handler_service_id',
            'token_extractors' => ['BAR', 'FOO'],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
    }

    public function testDefaultTokenHandlerConfiguration()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => 'in_memory_token_handler_service_id',
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));
    }

    public function testIdTokenHandlerConfiguration()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => ['id' => 'in_memory_token_handler_service_id'],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));
    }

    public function testCasTokenHandlerConfiguration()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => ['cas' => ['validation_url' => 'https://www.example.com/cas/validate']],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $arguments = $container->getDefinition('security.access_token_handler.firewall1')->getArguments();
        $this->assertSame((string) $arguments[0], 'request_stack');
        $this->assertSame($arguments[1], 'https://www.example.com/cas/validate');
        $this->assertSame($arguments[2], 'cas');
        $this->assertNull($arguments[3]);
    }

    public function testCasTokenHandlerConfigurationIsNotSharedBetweenFirewalls()
    {
        $container = new ContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());

        $factory->createAuthenticator($container, 'firewall1', $this->processConfig([
            'token_handler' => ['cas' => ['validation_url' => 'https://www.example.com/cas/validate', 'prefix' => 'prefix1', 'http_client' => 'http_client1']],
        ], $factory), 'userprovider');
        $factory->createAuthenticator($container, 'firewall2', $this->processConfig([
            'token_handler' => ['cas' => ['validation_url' => 'https://www.example.org/cas/validate']],
        ], $factory), 'userprovider');

        $this->assertEquals(
            [new Reference('request_stack'), 'https://www.example.com/cas/validate', 'prefix1', new Reference('http_client1')],
            $container->getDefinition('security.access_token_handler.firewall1')->getArguments()
        );
        $this->assertEquals(
            [new Reference('request_stack'), 'https://www.example.org/cas/validate', 'cas', null],
            $container->getDefinition('security.access_token_handler.firewall2')->getArguments()
        );
    }

    public function testInvalidOidcTokenHandlerConfigurationKeyMissing()
    {
        $config = [
            'token_handler' => [
                'oidc' => [
                    'algorithms' => ['RS256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You must set either "discovery" or "keyset".');

        $this->processConfig($config, $factory);
    }

    public function testOidcTokenHandlerConfigurationDefaultsToRs256()
    {
        $config = [
            'token_handler' => [
                'oidc' => [
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => 'keyset',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $this->assertSame(['RS256'], $finalizedConfig['token_handler']['oidc']['algorithms']);
    }

    public function testOidcTokenHandlerConfigurationWithMultipleAlgorithms()
    {
        $container = new ContainerBuilder();
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"},{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $expected = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc.signature'))
                ->replaceArgument(0, ['RS256', 'ES256']),
            'index_1' => (new ChildDefinition('security.access_token_handler.oidc.jwkset'))
                ->replaceArgument(0, $jwkset),
            'index_2' => 'audience',
            'index_3' => ['https://www.example.com'],
            'index_4' => 'sub',
            'index_7' => 0,
            'index_8' => false,
        ];
        $this->assertEquals($expected, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());

        // Assert that the handler does NOT have the kernel.reset tag when discovery is NOT enabled
        $tags = $container->getDefinition('security.access_token_handler.firewall1')->getTags();
        $this->assertArrayNotHasKey('kernel.reset', $tags);
    }

    public function testOidcTokenHandlerConfigurationWithSeveralAudiences()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => true,
                    'issuers' => ['https://www.example.com'],
                    'audience' => ['https://api.example.com', 'https://admin.example.com'],
                    'keyset' => '{"keys":[]}',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertSame(['https://api.example.com', 'https://admin.example.com'], $container->getDefinition('security.access_token_handler.firewall1')->getArgument(2));
    }

    public function testOidcTokenHandlerConfigurationWithEncryption()
    {
        $container = new ContainerBuilder();
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"},{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                    'encryption' => [
                        'enabled' => true,
                        'keyset' => $jwkset,
                        'algorithms' => ['RSA-OAEP', 'RSA1_5'],
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));
    }

    public function testInvalidOidcTokenHandlerConfigurationMissingEncryptionKeyset()
    {
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"},{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                    'encryption' => [
                        'enabled' => true,
                        'algorithms' => ['RSA-OAEP', 'RSA1_5'],
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The child config "keyset" under "access_token.token_handler.oidc.encryption" must be configured: JSON-encoded JWKSet used to decrypt the token (must contain a list of valid private keys).');

        $this->processConfig($config, $factory);
    }

    public function testInvalidOidcTokenHandlerConfigurationMissingAlgorithm()
    {
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"},{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                    'encryption' => [
                        'enabled' => true,
                        'keyset' => $jwkset,
                        'algorithms' => [],
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The path "access_token.token_handler.oidc.encryption.algorithms" should have at least 1 element(s) defined.');

        $this->processConfig($config, $factory);
    }

    public function testOidcTokenHandlerConfigurationWithDiscovery()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://www.example.com/realms/demo/',
                        'cache' => [
                            'id' => 'oidc_cache',
                        ],
                    ],
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $expectedArgs = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc.signature'))
                ->replaceArgument(0, ['RS256', 'ES256']),
            'index_1' => null,
            'index_2' => 'audience',
            'index_3' => ['https://www.example.com'],
            'index_4' => 'sub',
            'index_7' => 0,
            'index_8' => false,
        ];
        $expectedCalls = [
            [
                'enableDiscovery',
                [
                    new Reference('oidc_cache'),
                    [
                        (new ChildDefinition('security.access_token_handler.oidc_discovery.http_client'))
                        ->replaceArgument(0, ['base_uri' => 'https://www.example.com/realms/demo/']),
                    ],
                    'security.access_token_handler.firewall1.oidc_configuration',
                    true,
                ],
            ],
        ];
        $this->assertEquals($expectedArgs, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
        $this->assertEquals($expectedCalls, $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls());

        // Assert that the handler has the kernel.reset tag when discovery is enabled
        $tags = $container->getDefinition('security.access_token_handler.firewall1')->getTags();
        $this->assertArrayHasKey('kernel.reset', $tags);
        $this->assertSame(['method' => 'reset', 'on_invalid' => 'ignore'], $tags['kernel.reset'][0]);
    }

    public function testOidcTokenHandlerConfigurationWithDiscoveryAndEncryption()
    {
        $container = new ContainerBuilder();
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://www.example.com/realms/demo/',
                        'cache' => [
                            'id' => 'oidc_cache',
                        ],
                    ],
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'encryption' => [
                        'enabled' => true,
                        'enforce' => true,
                        'keyset' => $jwkset,
                        'algorithms' => ['ECDH-ES', 'A128GCM'],
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $calls = array_column($container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls(), 1, 0);

        $this->assertArrayHasKey('enableDiscovery', $calls);
        $this->assertEquals([
            (new ChildDefinition('security.access_token_handler.oidc.jwkset'))
                ->replaceArgument(0, $jwkset),
            (new ChildDefinition('security.access_token_handler.oidc.encryption'))
                ->replaceArgument(0, ['ECDH-ES', 'A128GCM']),
            true,
        ], $calls['enableJweSupport'] ?? null);
    }

    public function testOidcTokenHandlerConfigurationWithMultipleDiscoveryBaseUri()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => [
                            'https://www.example.com/realms/demo/',
                            'https://www.api.com/realms/api/',
                        ],
                        'cache' => [
                            'id' => 'oidc_cache',
                        ],
                    ],
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $expectedArgs = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc.signature'))
                ->replaceArgument(0, ['RS256', 'ES256']),
            'index_1' => null,
            'index_2' => 'audience',
            'index_3' => ['https://www.example.com'],
            'index_4' => 'sub',
            'index_7' => 0,
            'index_8' => false,
        ];
        $expectedCalls = [
            [
                'enableDiscovery',
                [
                    new Reference('oidc_cache'),
                    [
                        (new ChildDefinition('security.access_token_handler.oidc_discovery.http_client'))
                        ->replaceArgument(0, ['base_uri' => 'https://www.example.com/realms/demo/']),
                        (new ChildDefinition('security.access_token_handler.oidc_discovery.http_client'))
                            ->replaceArgument(0, ['base_uri' => 'https://www.api.com/realms/api/']),
                    ],
                    'security.access_token_handler.firewall1.oidc_configuration',
                    true,
                ],
            ],
        ];
        $this->assertEquals($expectedArgs, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
        $this->assertEquals($expectedCalls, $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls());

        // Assert that the handler has the kernel.reset tag when discovery is enabled
        $tags = $container->getDefinition('security.access_token_handler.firewall1')->getTags();
        $this->assertArrayHasKey('kernel.reset', $tags);
        $this->assertSame(['method' => 'reset', 'on_invalid' => 'ignore'], $tags['kernel.reset'][0]);
    }

    public function testOidcTokenHandlerDiscoveryCachesInTheDiscoveryPoolByDefault()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://www.example.com/realms/demo/',
                    ],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $factory->createAuthenticator($container, 'firewall1', $this->processConfig($config, $factory), 'userprovider');

        [[$method, $arguments]] = $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls();
        $this->assertSame('enableDiscovery', $method);
        $this->assertEquals(new Reference('cache.security.discovery'), $arguments[0]);
    }

    public function testOidcTokenHandlerDiscoveryLeavesTheIssuersToTheDiscoveryDocumentsByDefault()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://www.example.com/realms/demo/',
                        'check_issuer' => true,
                    ],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $factory->createAuthenticator($container, 'firewall1', $this->processConfig($config, $factory), 'userprovider');

        $this->assertSame([], $container->getDefinition('security.access_token_handler.firewall1')->getArgument(3));
    }

    public function testOidcTokenHandlerRequiresIssuersWithoutDiscovery()
    {
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'keyset' => 'keyset',
                    'audience' => 'audience',
                ],
            ],
        ];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "access_token.token_handler.oidc": You must set "issuers" when "discovery" is not set.');

        $this->processConfig($config, new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    #[DataProvider('provideEnforceKeyUsageVerification')]
    public function testOidcTokenHandlerEnableDiscoveryArgsMatchMethodSignature(bool $enforceKeyUsageVerification)
    {
        if (!class_exists(OidcTokenHandler::class)) {
            $this->markTestSkipped('OidcTokenHandler not available.');
        }
        if (!interface_exists(HttpClientInterface::class)) {
            $this->markTestSkipped('HttpClient component not available.');
        }

        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://www.example.com/realms/demo/',
                        'cache' => ['id' => 'oidc_cache'],
                        'enforce_key_usage_verification' => $enforceKeyUsageVerification,
                    ],
                    'algorithms' => ['RS256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);
        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $methodCalls = $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls();
        $this->assertSame('enableDiscovery', $methodCalls[0][0]);

        $reflection = new \ReflectionMethod(OidcTokenHandler::class, 'enableDiscovery');
        $this->assertLessThanOrEqual($reflection->getNumberOfParameters(), \count($methodCalls[0][1]), 'Recorded enableDiscovery call must not pass more arguments than the method accepts.');

        $handler = new OidcTokenHandler(new AlgorithmManager([]), null, 'audience', ['https://www.example.com'], 'sub', null, new Clock(), 0, true);
        $cache = $this->createStub(CacheInterface::class);
        $httpClient = $this->createStub(HttpClientInterface::class);
        $callArgs = $methodCalls[0][1];
        $callArgs[0] = $cache;
        $callArgs[1] = [$httpClient];

        $handler->enableDiscovery(...$callArgs);

        $reflectedProperty = new \ReflectionProperty(OidcTokenHandler::class, 'enforceKeyUsageVerification');
        $this->assertSame($enforceKeyUsageVerification, $reflectedProperty->getValue($handler));
    }

    public static function provideEnforceKeyUsageVerification(): iterable
    {
        yield 'enforced' => [true];
        yield 'not enforced' => [false];
    }

    #[DataProvider('provideDiscoveryIssuerChecks')]
    public function testOidcTokenHandlerDiscoveryKeysTheClientsByTheIssuerTheyMustAnnounce(array $discovery, array $expectedBaseUris)
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => $discovery + [
                        'base_uri' => ['https://my-idp.example.com/', 'https://login.microsoftonline.com/tenant-id/'],
                        'cache' => ['id' => 'oidc_cache'],
                    ],
                    'issuers' => ['https://my-idp.example.com/', 'https://sts.windows.net/tenant-id/'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $factory->createAuthenticator($container, 'firewall1', $this->processConfig($config, $factory), 'userprovider');

        $methodCalls = $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls();
        $this->assertSame('enableDiscovery', $methodCalls[0][0]);
        $this->assertSame($expectedBaseUris, array_map(static fn (ChildDefinition $client) => $client->getArgument(0)['base_uri'], $methodCalls[0][1][1]));
    }

    public static function provideDiscoveryIssuerChecks(): iterable
    {
        $unchecked = [0 => 'https://my-idp.example.com/', 1 => 'https://login.microsoftonline.com/tenant-id/'];

        yield 'omitted' => [[], $unchecked];
        yield 'false' => [['check_issuer' => false], $unchecked];
        yield 'null' => [['check_issuer' => null], $unchecked];
        yield 'true' => [['check_issuer' => true], [
            'https://my-idp.example.com/' => 'https://my-idp.example.com/',
            'https://login.microsoftonline.com/tenant-id/' => 'https://login.microsoftonline.com/tenant-id/',
        ]];
        yield 'a map' => [['check_issuer' => ['https://login.microsoftonline.com/tenant-id/' => 'https://sts.windows.net/tenant-id/']], [
            'https://my-idp.example.com/' => 'https://my-idp.example.com/',
            'https://sts.windows.net/tenant-id/' => 'https://login.microsoftonline.com/tenant-id/',
        ]];
        yield 'a map keyed by a URL with a dash' => [['check_issuer' => ['https://my-idp.example.com/' => 'https://issuer.example.com']], [
            'https://issuer.example.com' => 'https://my-idp.example.com/',
            'https://login.microsoftonline.com/tenant-id/' => 'https://login.microsoftonline.com/tenant-id/',
        ]];
        yield 'an empty map' => [['check_issuer' => []], [
            'https://my-idp.example.com/' => 'https://my-idp.example.com/',
            'https://login.microsoftonline.com/tenant-id/' => 'https://login.microsoftonline.com/tenant-id/',
        ]];
    }

    public function testOidcTokenHandlerDiscoveryIssuerChecksAreMergedByBaseUri()
    {
        $nodeDefinition = new ArrayNodeDefinition('access_token');
        (new AccessTokenFactory($this->createTokenHandlerFactories()))->addConfiguration($nodeDefinition);

        $config = (new Processor())->process($nodeDefinition->getNode(), [
            [
                'token_handler' => [
                    'oidc' => [
                        'enforce_at_jwt_type' => false,
                        'discovery' => [
                            'base_uri' => ['https://my-idp.example.com/', 'https://login.microsoftonline.com/tenant-id/'],
                            'cache' => ['id' => 'oidc_cache'],
                            'check_issuer' => ['https://my-idp.example.com/' => 'https://issuer.example.com'],
                        ],
                        'issuers' => ['https://issuer.example.com', 'https://sts.windows.net/tenant-id/'],
                        'audience' => 'audience',
                    ],
                ],
            ],
            [
                'token_handler' => [
                    'oidc' => [
                        'discovery' => [
                            'check_issuer' => ['https://login.microsoftonline.com/tenant-id/' => 'https://sts.windows.net/tenant-id/'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame([
            'https://my-idp.example.com/' => 'https://issuer.example.com',
            'https://login.microsoftonline.com/tenant-id/' => 'https://sts.windows.net/tenant-id/',
        ], $config['token_handler']['oidc']['discovery']['check_issuer']);
    }

    public function testOidcTokenHandlerDiscoveryRejectsAnIssuerCheckForAnotherUri()
    {
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://login.microsoftonline.com/tenant-id/',
                        'cache' => ['id' => 'oidc_cache'],
                        'check_issuer' => ['https://login.microsoftonline.com/other-tenant-id/' => 'https://sts.windows.net/tenant-id/'],
                    ],
                    'issuers' => ['https://sts.windows.net/tenant-id/'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "access_token.token_handler.oidc.discovery": The "check_issuer" option lists "https://login.microsoftonline.com/other-tenant-id/", which is not a "base_uri".');

        $this->processConfig($config, new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    public function testOidcTokenHandlerDiscoveryRejectsAnIssuerExpectedFromSeveralBaseUris()
    {
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => ['https://my-idp.example.com/', 'https://my-idp.example.com/v2/'],
                        'cache' => ['id' => 'oidc_cache'],
                        'check_issuer' => ['https://my-idp.example.com/v2/' => 'https://my-idp.example.com'],
                    ],
                    'issuers' => ['https://my-idp.example.com/'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "access_token.token_handler.oidc.discovery": The "check_issuer" option expects the issuer "https://my-idp.example.com" from more than one "base_uri".');

        $this->processConfig($config, new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    public function testOidcUserInfoTokenHandlerConfigurationWithExistingClient()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc_user_info' => [
                    'base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo',
                    'client' => 'oidc.client',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $expected = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc_user_info.http_client'))
                ->setFactory([new Reference('oidc.client'), 'withOptions'])
                ->replaceArgument(0, ['base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo']),
            'index_2' => 'sub',
        ];
        $this->assertEquals($expected, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
    }

    #[DataProvider('getOidcUserInfoConfiguration')]
    public function testOidcUserInfoTokenHandlerConfigurationWithBaseUri(array|string $configuration)
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => ['oidc_user_info' => $configuration],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $expected = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc_user_info.http_client'))
                ->replaceArgument(0, ['base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo']),
            'index_2' => 'sub',
        ];

        if (!interface_exists(HttpClientInterface::class)) {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('You cannot use the "oidc_user_info" token handler since the HttpClient component is not installed. Try running "composer require symfony/http-client".');
        }

        $this->assertEquals($expected, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());

        // Assert that the handler does NOT have the kernel.reset tag when discovery is NOT enabled
        $tags = $container->getDefinition('security.access_token_handler.firewall1')->getTags();
        $this->assertArrayNotHasKey('kernel.reset', $tags);
    }

    public static function getOidcUserInfoConfiguration(): iterable
    {
        yield [['base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo']];
        yield ['https://www.example.com/realms/demo/protocol/openid-connect/userinfo'];
    }

    public function testOidcUserInfoTokenHandlerConfigurationWithDiscovery()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc_user_info' => [
                    'discovery' => [
                        'cache' => [
                            'id' => 'oidc_cache',
                        ],
                    ],
                    'base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $expectedArgs = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc_user_info.http_client'))
                ->replaceArgument(0, ['base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo']),
            'index_2' => 'sub',
        ];
        $expectedCalls = [
            [
                'enableDiscovery',
                [
                    new Reference('oidc_cache'),
                    'security.access_token_handler.firewall1.oidc_configuration',
                ],
            ],
        ];
        $this->assertEquals($expectedArgs, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
        $this->assertEquals($expectedCalls, $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls());

        // Assert that the handler has the kernel.reset tag when discovery is enabled
        $tags = $container->getDefinition('security.access_token_handler.firewall1')->getTags();
        $this->assertArrayHasKey('kernel.reset', $tags);
        $this->assertSame(['method' => 'reset', 'on_invalid' => 'ignore'], $tags['kernel.reset'][0]);
    }

    public function testOidcUserInfoTokenHandlerDiscoveryCachesInTheDiscoveryPoolByDefault()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc_user_info' => [
                    'discovery' => [],
                    'base_uri' => 'https://www.example.com/realms/demo/',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $factory->createAuthenticator($container, 'firewall1', $this->processConfig($config, $factory), 'userprovider');

        $this->assertEquals([
            [
                'enableDiscovery',
                [
                    new Reference('cache.security.discovery'),
                    'security.access_token_handler.firewall1.oidc_configuration',
                ],
            ],
        ], $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls());
    }

    public function testMultipleTokenHandlersSet()
    {
        $config = [
            'token_handler' => [
                'id' => 'in_memory_token_handler_service_id',
                'oidc_user_info' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo',
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You cannot configure multiple token handlers.');

        $this->processConfig($config, $factory);
    }

    public function testOAuth2TokenHandlerConfiguration()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => ['oauth2' => true],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.firewall1'));
        $this->assertTrue($container->hasDefinition('security.access_token_handler.firewall1'));

        $this->assertEquals([
            'index_2' => [],
            'index_3' => null,
            'index_4' => null,
            'index_6' => 0,
        ], $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
    }

    public function testOAuth2TokenHandlerConfigurationWithAScopedClient()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'http_client' => 'oauth2.introspection',
                    'audience' => 'https://api.example.com',
                    'issuer' => 'https://www.example.com',
                    'claim' => 'username',
                    'allowed_time_drift' => 5,
                    'cache' => ['id' => 'oauth2_cache'],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $definition = $container->getDefinition('security.access_token_handler.firewall1');
        $this->assertEquals([
            'index_0' => new Reference('oauth2.introspection'),
            'index_2' => 'https://api.example.com',
            'index_3' => 'https://www.example.com',
            'index_4' => 'username',
            'index_6' => 5,
        ], $definition->getArguments());
        $this->assertEquals([
            ['enableCache', [new Reference('oauth2_cache'), 'security.access_token_handler.firewall1.introspection.', 60]],
        ], $definition->getMethodCalls());
    }

    public function testOAuth2TokenHandlerConfigurationWithSeveralAudiences()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'audience' => ['https://api.example.com', 'https://admin.example.com'],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertSame(['https://api.example.com', 'https://admin.example.com'], $container->getDefinition('security.access_token_handler.firewall1')->getArgument(2));
    }

    public function testOAuth2TokenHandlerConfigurationWithASignedResponse()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'audience' => 'https://api.example.com',
                    'issuer' => 'https://www.example.com',
                    'response_signature' => [
                        'enabled' => true,
                        'algorithms' => ['RS256'],
                        'keyset' => '{"keys":[]}',
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertEquals([
            [
                'enableSignedResponse',
                [
                    (new ChildDefinition('security.access_token_handler.oidc.signature'))->replaceArgument(0, ['RS256']),
                    (new ChildDefinition('security.access_token_handler.oidc.jwkset'))->replaceArgument(0, '{"keys":[]}'),
                    true,
                ],
            ],
        ], $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls());
    }

    public function testOAuth2TokenHandlerConfigurationWithASignedResponseDiscovery()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'audience' => 'https://api.example.com',
                    'issuer' => 'https://www.example.com',
                    'response_signature' => [
                        'discovery' => true,
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        [, [$method, $arguments]] = $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls();
        $this->assertSame('enableSignedResponseDiscovery', $method);
        $this->assertEquals(new Reference('cache.security.discovery'), $arguments[0]);
    }

    public function testOAuth2TokenHandlerConfigurationWithASignedResponseDisabled()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'http_client' => 'oauth2.client',
                    'response_signature' => false,
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertSame([], $container->getDefinition('security.access_token_handler.firewall1')->getMethodCalls());
    }

    public function testOAuth2TokenHandlerConfigurationSignedResponseDefaultsToRs256()
    {
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'http_client' => 'oauth2.client',
                    'issuer' => 'https://authorization-server.example.com/',
                    'audience' => 'https://api.example.com',
                    'response_signature' => [
                        'enabled' => true,
                        'keyset' => '{"keys":[]}',
                    ],
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $this->assertSame(['RS256'], $finalizedConfig['token_handler']['oauth2']['response_signature']['algorithms']);
    }

    public function testOAuth2TokenHandlerConfigurationWithASignedResponseAndNoIssuer()
    {
        $config = [
            'token_handler' => [
                'oauth2' => [
                    'audience' => 'https://api.example.com',
                    'response_signature' => [
                        'enabled' => true,
                        'algorithms' => ['RS256'],
                        'keyset' => '{"keys":[]}',
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "issuer" and "audience" options of the "oauth2" token handler are required when "response_signature" is enabled: RFC 9701 §5 makes "iss" and "aud" mandatory claims of the response.');

        $this->processConfig($config, new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    public function testOAuth2TokenHandlerConfigurationWithAClientAsAString()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => ['oauth2' => 'oauth2.introspection'],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertEquals(new Reference('oauth2.introspection'), $container->getDefinition('security.access_token_handler.firewall1')->getArgument(0));
    }

    public function testNoTokenHandlerSet()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You must set a token handler.');

        $config = [
            'token_handler' => [],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $this->processConfig($config, $factory);
    }

    public function testNoExtractorsDefined()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The path "access_token.token_extractors" should have at least 1 element(s) defined.');
        $config = [
            'token_handler' => 'in_memory_token_handler_service_id',
            'success_handler' => 'success_handler_service_id',
            'failure_handler' => 'failure_handler_service_id',
            'token_extractors' => [],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $this->processConfig($config, $factory);
    }

    public function testNoHandlerDefined()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The child config "token_handler" under "access_token" must be configured.');
        $config = [
            'success_handler' => 'success_handler_service_id',
            'failure_handler' => 'failure_handler_service_id',
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $this->processConfig($config, $factory);
    }

    private function processConfig(array $config, AccessTokenFactory $factory)
    {
        $nodeDefinition = new ArrayNodeDefinition('access_token');
        $factory->addConfiguration($nodeDefinition);

        $node = $nodeDefinition->getNode();
        $normalizedConfig = $node->normalize($config);

        return $node->finalize($normalizedConfig);
    }

    public function testTheTokensOfAFirewallAreBearerTokensByDefault()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig(['token_handler' => 'in_memory_token_handler_service_id'], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertNull($container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(7));
        $this->assertFalse($container->hasDefinition('security.authenticator.access_token.sender_constraint.dpop.firewall1'));
        $this->assertSame('security.access_token_extractor.header', (string) $container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(1));
    }

    public function testDpopBindsTheTokensOfTheFirewallToTheKeyOfTheirProof()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'dpop' => true,
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $senderConstraintId = 'security.authenticator.access_token.sender_constraint.dpop.firewall1';
        $this->assertSame($senderConstraintId, (string) $container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(7));

        $senderConstraint = $container->getDefinition($senderConstraintId);
        $this->assertSame(['ES256', 'RS256'], $senderConstraint->getArgument(0)->getArgument(0));
        $this->assertSame('cache.security', (string) $senderConstraint->getArgument(1));
        $this->assertSame(60, $senderConstraint->getArgument(3));
        $this->assertSame(5, $senderConstraint->getArgument(4));

        // the same constraint names the scheme of the 403 a missing scope is answered with
        $this->assertSame($senderConstraintId, (string) $container->getDefinition('security.fallback_access_denied_handler.firewall1')->getArgument(3));
    }

    /**
     * A token handler reading nothing of the access token never hands over a "cnf" claim, so a bound
     * token cannot be recognized for one and every request would be refused.
     */
    #[DataProvider('provideTokenHandlersReadingNothingOfTheToken')]
    public function testDpopIsRefusedWithATokenHandlerThatReadsNothingOfTheToken(array $tokenHandler, string $key)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig(['token_handler' => $tokenHandler, 'dpop' => true], $factory);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('The "dpop" option of the "firewall1" firewall cannot be used with the "%s" token handler', $key));

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');
    }

    public static function provideTokenHandlersReadingNothingOfTheToken(): iterable
    {
        yield 'the claims of the user the provider answers' => [['oidc_user_info' => ['base_uri' => 'https://www.example.com/userinfo', 'client' => 'oidc.client']], 'oidc_user_info'];
        yield 'the ticket a CAS server validates' => [['cas' => ['validation_url' => 'https://www.example.com/cas/validate']], 'cas'];
    }

    /**
     * The two handlers that read the claims of the token itself, the "cnf" of a bound one among them.
     */
    #[DataProvider('provideTokenHandlersReadingTheToken')]
    public function testDpopIsAcceptedWithATokenHandlerReadingTheToken(array $tokenHandler)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig(['token_handler' => $tokenHandler, 'dpop' => true], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.authenticator.access_token.sender_constraint.dpop.firewall1'));
    }

    public static function provideTokenHandlersReadingTheToken(): iterable
    {
        yield 'the signed token itself' => [['oidc' => ['algorithms' => ['ES256'], 'issuers' => ['https://www.example.com'], 'audience' => 'audience', 'keyset' => 'keyset', 'enforce_at_jwt_type' => true]]];
        yield 'the introspection response' => [['oauth2' => true]];
    }

    public function testADpopBoundTokenIsReadFromTheSchemeItIsPresentedUnder()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'dpop' => true,
            'resource_metadata' => ['resource' => 'https://api.example.com'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertSame('security.access_token_extractor.dpop_header', (string) $container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(1));
        // RFC 9728, Section 2: the method is where the token travels, which the scheme does not change
        $this->assertSame(['header'], $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1']['bearer_methods_supported']);
    }

    public function testTheResourceMetadataOfADpopFirewallAnnouncesThatItRequiresBoundTokens()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'dpop' => ['algorithms' => ['ES256', 'PS256']],
            'resource_metadata' => ['resource' => 'https://api.example.com'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1'];
        $this->assertSame(['ES256', 'PS256'], $metadata['dpop_signing_alg_values_supported']);
        $this->assertTrue($metadata['dpop_bound_access_tokens_required']);
    }

    public function testTheResourceMetadataOfABearerFirewallSaysNothingOfDpop()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'resource_metadata' => ['resource' => 'https://api.example.com'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1'];
        $this->assertArrayNotHasKey('dpop_signing_alg_values_supported', $metadata);
        $this->assertArrayNotHasKey('dpop_bound_access_tokens_required', $metadata);
    }

    public function testNoResourceMetadataIsServedByDefault()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig(['token_handler' => 'in_memory_token_handler_service_id'], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertNull($container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(6));
        $this->assertSame([], $container->getParameter('security.access_token.resource_metadata_paths'));
        $this->assertSame([], $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0));
    }

    public function testResourceMetadataIsServedAtTheWellKnownPath()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'resource_metadata' => [
                'authorization_servers' => 'https://accounts.example.com',
                'scopes_supported' => ['profile', 'email'],
                'resource_name' => 'My API',
            ],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        // without a "resource", the URL can only be resolved against the incoming request
        $this->assertSame('/.well-known/oauth-protected-resource', $container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(6));
        $this->assertSame(['firewall1' => '/.well-known/oauth-protected-resource'], $container->getParameter('security.access_token.resource_metadata_paths'));
        $this->assertSame(['firewall1' => [
            'authorization_servers' => ['https://accounts.example.com'],
            'scopes_supported' => ['profile', 'email'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'My API',
        ]], $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0));
    }

    public function testTheResourcePathIsInsertedAfterTheWellKnownPath()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'resource_metadata' => ['resource' => 'https://api.example.com:8443/v1/'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertSame('https://api.example.com:8443/.well-known/oauth-protected-resource/v1', $container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(6));
        $this->assertSame(['firewall1' => '/.well-known/oauth-protected-resource/v1'], $container->getParameter('security.access_token.resource_metadata_paths'));
        $this->assertSame(['firewall1' => [
            'resource' => 'https://api.example.com:8443/v1/',
            'bearer_methods_supported' => ['header'],
        ]], $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0));
    }

    #[DataProvider('provideBearerMethods')]
    public function testBearerMethodsAreDeducedFromTheTokenExtractors(array $extractors, array $expected)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'token_extractors' => $extractors,
            'resource_metadata' => [],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1'];
        $this->assertSame($expected, $metadata['bearer_methods_supported'] ?? []);
    }

    public static function provideBearerMethods(): iterable
    {
        yield 'aliases' => [['header', 'request_body', 'query_string'], ['header', 'body', 'query']];
        yield 'service ids' => [['security.access_token_extractor.query_string'], ['query']];
        yield 'the same method twice' => [['header', 'security.access_token_extractor.header'], ['header']];
        yield 'a custom extractor names no method' => [['custom_extractor_service_id'], []];
        yield 'a custom extractor next to a known one' => [['custom_extractor_service_id', 'header'], ['header']];
    }

    public function testConfiguredBearerMethodsWinOverTheDeducedOnes()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'token_extractors' => ['custom_extractor_service_id'],
            'resource_metadata' => ['bearer_methods_supported' => 'header'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1'];
        $this->assertSame(['header'], $metadata['bearer_methods_supported']);
    }

    #[DataProvider('provideTokenHandlerIssuers')]
    public function testAuthorizationServersDefaultToTheIssuersOfTheTokenHandler(array $tokenHandler, ?array $expected)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => $tokenHandler,
            'resource_metadata' => [],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1'];
        $this->assertSame($expected, $metadata['authorization_servers'] ?? null);
    }

    public static function provideTokenHandlerIssuers(): iterable
    {
        yield 'oidc' => [['oidc' => ['enforce_at_jwt_type' => false, 'keyset' => 'keyset', 'audience' => 'audience', 'issuers' => ['https://accounts.example.com', 'https://login.example.com']]], ['https://accounts.example.com', 'https://login.example.com']];
        yield 'oidc with discovery' => [['oidc' => ['enforce_at_jwt_type' => false, 'discovery' => ['base_uri' => 'https://accounts.example.com/'], 'audience' => 'audience', 'issuers' => ['https://accounts.example.com']]], ['https://accounts.example.com']];
        // the issuer announced by the discovery document is only known at runtime
        yield 'oidc with discovery and no issuers' => [['oidc' => ['enforce_at_jwt_type' => false, 'discovery' => ['base_uri' => 'https://accounts.example.com/'], 'audience' => 'audience']], null];
        yield 'oauth2' => [['oauth2' => ['issuer' => 'https://accounts.example.com']], ['https://accounts.example.com']];
        yield 'oauth2 without issuer' => [['oauth2' => true], null];
        yield 'a service' => [['id' => 'in_memory_token_handler_service_id'], null];
    }

    public function testConfiguredAuthorizationServersWinOverTheIssuersOfTheTokenHandler()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => ['oauth2' => ['issuer' => 'https://accounts.example.com']],
            'resource_metadata' => ['authorization_servers' => 'https://login.example.com'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $metadata = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)['firewall1'];
        $this->assertSame(['https://login.example.com'], $metadata['authorization_servers']);
    }

    #[DataProvider('provideTokenHandlersDefaultingAudienceToResource')]
    public function testAudienceDefaultsToTheResourceOfResourceMetadata(array $tokenHandler)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => $tokenHandler,
            'resource_metadata' => ['resource' => 'https://api.example.com/v1'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertSame('https://api.example.com/v1', $container->getDefinition('security.access_token_handler.firewall1')->getArgument(2));
    }

    public static function provideTokenHandlersDefaultingAudienceToResource(): iterable
    {
        yield 'oidc' => [['oidc' => ['enforce_at_jwt_type' => true, 'keyset' => 'keyset', 'issuers' => ['https://accounts.example.com']]]];
        yield 'oauth2' => [['oauth2' => true]];
        yield 'oauth2 with signed response' => [['oauth2' => ['issuer' => 'https://accounts.example.com', 'response_signature' => ['enabled' => true, 'keyset' => '{"keys":[]}']]]];
    }

    #[DataProvider('provideTokenHandlersWithConfiguredAudience')]
    public function testConfiguredAudienceWinsOverTheResourceOfResourceMetadata(array $tokenHandler)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => $tokenHandler,
            'resource_metadata' => ['resource' => 'https://api.example.com/v1'],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertSame('showcase-api', $container->getDefinition('security.access_token_handler.firewall1')->getArgument(2));
    }

    public static function provideTokenHandlersWithConfiguredAudience(): iterable
    {
        yield 'oidc' => [['oidc' => ['enforce_at_jwt_type' => true, 'keyset' => 'keyset', 'issuers' => ['https://accounts.example.com'], 'audience' => 'showcase-api']]];
        yield 'oauth2' => [['oauth2' => ['audience' => 'showcase-api']]];
    }

    #[DataProvider('provideConfigsWithoutAResourceUrl')]
    public function testOidcAudienceIsRequiredWhenResourceMetadataHasNoResourceUrl(array $extraConfig)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You must set the "audience" of the "oidc" token handler when the "resource" of "resource_metadata" is not a URL.');

        $this->processConfig([
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => true,
                    'keyset' => 'keyset',
                    'issuers' => ['https://accounts.example.com'],
                ],
            ],
        ] + $extraConfig, new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    #[DataProvider('provideConfigsWithoutAResourceUrl')]
    public function testOAuth2SignedResponseRequiresAudienceWhenResourceMetadataHasNoResourceUrl(array $extraConfig)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "issuer" and "audience" options of the "oauth2" token handler are required when "response_signature" is enabled: RFC 9701 §5 makes "iss" and "aud" mandatory claims of the response.');

        $this->processConfig([
            'token_handler' => [
                'oauth2' => [
                    'issuer' => 'https://accounts.example.com',
                    'response_signature' => [
                        'enabled' => true,
                        'keyset' => '{"keys":[]}',
                    ],
                ],
            ],
        ] + $extraConfig, new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    public static function provideConfigsWithoutAResourceUrl(): iterable
    {
        yield 'no resource_metadata' => [[]];
        yield 'resource_metadata without a resource' => [['resource_metadata' => []]];
        yield 'resource_metadata with a path' => [['resource_metadata' => ['resource' => '/v1']]];
    }

    public function testEachFirewallGetsItsOwnMetadata()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());

        foreach (['firewall1' => 'https://example.com/api', 'firewall2' => 'https://example.com/admin'] as $firewallName => $resource) {
            $config = $this->processConfig([
                'token_handler' => 'in_memory_token_handler_service_id',
                'resource_metadata' => ['resource' => $resource],
            ], $factory);

            $factory->createAuthenticator($container, $firewallName, $config, 'userprovider');
        }

        $this->assertSame([
            'firewall1' => '/.well-known/oauth-protected-resource/api',
            'firewall2' => '/.well-known/oauth-protected-resource/admin',
        ], $container->getParameter('security.access_token.resource_metadata_paths'));
        $this->assertSame(['firewall1', 'firewall2'], array_keys($container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller')->getArgument(0)));
    }

    #[DataProvider('provideInvalidResourceIdentifiers')]
    public function testInvalidResourceIdentifier(string $resource)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The protected resource "resource" identifier must be an HTTPS URL without a fragment');

        $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'resource_metadata' => ['resource' => $resource],
        ], new AccessTokenFactory($this->createTokenHandlerFactories()));
    }

    public static function provideInvalidResourceIdentifiers(): iterable
    {
        yield 'a host without a scheme' => ['api.example.com/v1'];
        yield 'not HTTPS' => ['http://api.example.com'];
        yield 'a test domain over HTTP' => ['http://api.example.test'];
        yield 'with a fragment' => ['https://api.example.com/v1#api'];
        yield 'no URL at all' => ['https://api.example.com:port/v1'];
        yield 'a path with a fragment' => ['/v1#api'];
        yield 'a network-path reference' => ['//api.example.com/v1'];
    }

    #[DataProvider('provideValidResourceIdentifiers')]
    public function testValidResourceIdentifier(string $resource, string $expectedPath, string $expectedUri)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig([
            'token_handler' => 'in_memory_token_handler_service_id',
            'resource_metadata' => ['resource' => $resource],
        ], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertSame($expectedPath, $container->getParameter('security.access_token.resource_metadata_paths')['firewall1']);
        $this->assertSame($expectedUri, $container->getDefinition('security.authenticator.access_token.firewall1')->getArgument(6));
    }

    public static function provideValidResourceIdentifiers(): iterable
    {
        yield 'HTTPS' => ['https://api.example.com', '/.well-known/oauth-protected-resource', 'https://api.example.com/.well-known/oauth-protected-resource'];
        yield 'a loopback host over HTTP' => ['http://127.0.0.1:8000/api', '/.well-known/oauth-protected-resource/api', 'http://127.0.0.1:8000/.well-known/oauth-protected-resource/api'];
        yield 'a localhost subdomain over HTTP' => ['http://api.localhost', '/.well-known/oauth-protected-resource', 'http://api.localhost/.well-known/oauth-protected-resource'];
        // a query is only a SHOULD NOT, and RFC 9728, Section 3.1 keeps it after the path
        yield 'with a query' => ['https://api.example.com/v1?tenant=acme', '/.well-known/oauth-protected-resource/v1', 'https://api.example.com/.well-known/oauth-protected-resource/v1?tenant=acme'];
        // a path is resolved against the origin of the request, as the default identifier is
        yield 'a path' => ['/v1/', '/.well-known/oauth-protected-resource/v1', '/.well-known/oauth-protected-resource/v1'];
        yield 'a path with a query' => ['/v1?tenant=acme', '/.well-known/oauth-protected-resource/v1', '/.well-known/oauth-protected-resource/v1?tenant=acme'];
    }

    #[DataProvider('provideBuiltInTokenHandlers')]
    public function testBuiltInTokenHandlersAreLazy(array $tokenHandler)
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig(['token_handler' => $tokenHandler], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertTrue($container->getDefinition('security.access_token_handler.firewall1')->isLazy());
    }

    public static function provideBuiltInTokenHandlers(): iterable
    {
        yield 'oidc' => [['oidc' => ['issuers' => ['https://www.example.com'], 'audience' => 'audience', 'keyset' => 'keyset', 'enforce_at_jwt_type' => true]]];
        yield 'oidc with discovery' => [['oidc' => ['issuers' => ['https://www.example.com'], 'audience' => 'audience', 'discovery' => ['base_uri' => 'https://www.example.com/realms/demo/'], 'enforce_at_jwt_type' => true]]];
        yield 'oidc_user_info' => [['oidc_user_info' => ['base_uri' => 'https://www.example.com/userinfo', 'client' => 'oidc.client']]];
        yield 'oauth2' => [['oauth2' => true]];
        yield 'cas' => [['cas' => ['validation_url' => 'https://www.example.com/cas/validate']]];
    }

    public function testATokenHandlerServiceIsLeftAsDefined()
    {
        $container = $this->createContainerBuilder();
        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $config = $this->processConfig(['token_handler' => 'in_memory_token_handler_service_id'], $factory);

        $factory->createAuthenticator($container, 'firewall1', $config, 'userprovider');

        $this->assertFalse($container->getDefinition('security.access_token_handler.firewall1')->isLazy());
    }

    private function createContainerBuilder(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('security.access_token.resource_metadata_paths', []);
        $container->register('security.authenticator.access_token.protected_resource_metadata_controller', ProtectedResourceMetadataController::class)
            ->setArguments([[]]);

        return $container;
    }

    private function createTokenHandlerFactories(): array
    {
        return [
            new ServiceTokenHandlerFactory(),
            new OidcUserInfoTokenHandlerFactory(),
            new OidcTokenHandlerFactory(),
            new CasTokenHandlerFactory(),
            new OAuth2TokenHandlerFactory(),
        ];
    }

    public function testOidcTokenGenerator()
    {
        if (!class_exists(OidcTokenGenerator::class)) {
            $this->markTestSkipped('OidcTokenGenerator not available.');
        }

        $container = new ContainerBuilder();
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"},{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertTrue($container->hasDefinition('security.access_token_handler.oidc.command.generate'));
        $this->assertTrue($container->getDefinition('security.access_token_handler.oidc.command.generate')->hasMethodCall('addGenerator'));
        $this->assertEquals([new Reference('clock')], $container->getDefinition('security.access_token_handler.oidc.command.generate')->getArguments());
    }

    public function testOidcTokenGeneratorCommandWithNoTokenHandler()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc_user_info' => [
                    'base_uri' => 'https://www.example.com/realms/demo/protocol/openid-connect/userinfo',
                    'client' => 'oidc.client',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertFalse($container->hasDefinition('security.access_token_handler.oidc.command.generate'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testNotSettingTheAtJwtTypeEnforcementIsDeprecated()
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"}]}',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $this->expectUserDeprecationMessage('Since symfony/security-bundle 8.2: Not setting the "enforce_at_jwt_type" option of the "oidc" token handler is deprecated, set it explicitly; it will default to true in 9.0.');

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $this->assertFalse($container->getDefinition('security.access_token_handler.firewall1')->getArgument(8));
    }

    public function testOidcTokenHandlerConfigurationWithEnforcedAtJwtType()
    {
        $container = new ContainerBuilder();
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                    'enforce_at_jwt_type' => true,
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $expected = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc.signature'))
                ->replaceArgument(0, ['RS256', 'ES256']),
            'index_1' => (new ChildDefinition('security.access_token_handler.oidc.jwkset'))
                ->replaceArgument(0, $jwkset),
            'index_2' => 'audience',
            'index_3' => ['https://www.example.com'],
            'index_4' => 'sub',
            'index_7' => 0,
            'index_8' => true,
        ];
        $this->assertEquals($expected, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
    }

    public function testOidcTokenHandlerConfigurationWithAllowedTimeDrift()
    {
        $container = new ContainerBuilder();
        $jwkset = '{"keys":[{"kty":"EC","crv":"P-256","x":"FtgMtrsKDboRO-Zo0XC7tDJTATHVmwuf9GK409kkars","y":"rWDE0ERU2SfwGYCo1DWWdgFEbZ0MiAXLRBBOzBgs_jY","d":"4G7bRIiKih0qrFxc0dtvkHUll19tTyctoCR3eIbOrO0"},{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}]}';
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'algorithms' => ['RS256', 'ES256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                    'keyset' => $jwkset,
                    'allowed_time_drift' => 5,
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $finalizedConfig = $this->processConfig($config, $factory);

        $factory->createAuthenticator($container, 'firewall1', $finalizedConfig, 'userprovider');

        $expected = [
            'index_0' => (new ChildDefinition('security.access_token_handler.oidc.signature'))
                ->replaceArgument(0, ['RS256', 'ES256']),
            'index_1' => (new ChildDefinition('security.access_token_handler.oidc.jwkset'))
                ->replaceArgument(0, $jwkset),
            'index_2' => 'audience',
            'index_3' => ['https://www.example.com'],
            'index_4' => 'sub',
            'index_7' => 5,
            'index_8' => false,
        ];
        $this->assertEquals($expected, $container->getDefinition('security.access_token_handler.firewall1')->getArguments());
    }

    public function testDecoratedOidcDiscoveryHandlerWithoutResetDoesNotBreakTheResetter()
    {
        $container = $this->compileDiscoveryResetContainer(true);

        $handler = $container->get('security.access_token_handler.firewall1');

        $this->assertInstanceOf(DecoratingOidcHandlerStub::class, $handler);

        $container->get('services_resetter')->reset();
    }

    public function testOidcDiscoveryHandlerIsResetWhenItIsNotDecorated()
    {
        $container = $this->compileDiscoveryResetContainer(false);

        $handler = $container->get('security.access_token_handler.firewall1');

        $this->assertInstanceOf(ResettableOidcHandlerStub::class, $handler);
        $this->assertSame(0, $handler->resets);

        $container->get('services_resetter')->reset();

        $this->assertSame(1, $handler->resets);
    }

    private function compileDiscoveryResetContainer(bool $decorate): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $config = [
            'token_handler' => [
                'oidc' => [
                    'enforce_at_jwt_type' => false,
                    'discovery' => [
                        'base_uri' => 'https://www.example.com/realms/demo/',
                        'cache' => [
                            'id' => 'oidc_cache',
                        ],
                    ],
                    'algorithms' => ['RS256'],
                    'issuers' => ['https://www.example.com'],
                    'audience' => 'audience',
                ],
            ],
        ];

        $factory = new AccessTokenFactory($this->createTokenHandlerFactories());
        $factory->createAuthenticator($container, 'firewall1', $this->processConfig($config, $factory), 'userprovider');

        $id = 'security.access_token_handler.firewall1';
        $tags = $container->getDefinition($id)->getTags();

        foreach (array_keys($container->getDefinitions()) as $serviceId) {
            if ('service_container' === $serviceId) {
                continue;
            }
            $container->removeDefinition($serviceId);
        }
        foreach (array_keys($container->getAliases()) as $aliasId) {
            $container->removeAlias($aliasId);
        }

        $container->register($id, ResettableOidcHandlerStub::class)
            ->setPublic(true)
            ->setTags($tags);

        if ($decorate) {
            $container->register(DecoratingOidcHandlerStub::class, DecoratingOidcHandlerStub::class)
                ->setPublic(true)
                ->setDecoratedService($id)
                ->setArguments([new Reference('.inner')]);
        }

        $container->register('services_resetter', ServicesResetter::class)
            ->setPublic(true)
            ->setArguments([new IteratorArgument([]), []]);
        $container->addCompilerPass(new ResettableServicePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -32);
        $container->compile();

        return $container;
    }
}

final class ResettableOidcHandlerStub
{
    public int $resets = 0;

    public function reset(): void
    {
        ++$this->resets;
    }
}

final class DecoratingOidcHandlerStub
{
    public function __construct(private object $inner)
    {
    }
}
