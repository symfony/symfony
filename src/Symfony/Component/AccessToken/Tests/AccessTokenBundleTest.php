<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AccessToken\AccessTokenBundle;
use Symfony\Component\AccessToken\AccessTokenManager;
use Symfony\Component\AccessToken\TokenFetcherInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class AccessTokenBundleTest extends TestCase
{
    public function testOAuthManagerUsesTheDefaultCacheAndLockFactory()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AccessTokenBundle()->getContainerExtension());
        $container->loadFromExtension('access_token', [
            'managers' => [
                'partner_api' => [
                    'oauth2' => [
                        'base_uri' => 'https://auth.example.com:8443/base/',
                        'token_endpoint' => '/oauth/token',
                        'client_id' => 'client',
                        'client_secret' => 'secret',
                        'http_client' => 'issuer.client',
                    ],
                ],
            ],
        ]);
        $container->register('cache.app', ArrayAdapter::class)->setArguments([0, false]);
        $container->register('lock.factory', LockFactory::class)->setArguments([new Definition(InMemoryStore::class)]);
        $container->register('issuer.client', MockHttpClient::class)->setSynthetic(true);
        $container->setAlias('test.manager', 'access_token.manager.partner_api')->setPublic(true);
        $container->compile();

        $container->set('issuer.client', new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://auth.example.com:8443/oauth/token', $url);
            $this->assertContains('Authorization: Basic '.base64_encode('client:secret'), $options['headers']);
            $this->assertSame('grant_type=client_credentials', $options['body']);

            return new JsonMockResponse(['access_token' => 'issued', 'token_type' => 'Bearer', 'expires_in' => 60]);
        }));

        $this->assertSame('issued', $container->get('test.manager')->getToken()->getValue());
    }

    public function testManagersUseDifferentCacheKeysWhenConfiguredSuffixesResolveToTheSameValue()
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AccessTokenBundle()->getContainerExtension());
        $container->setParameter('env(ACCESS_TOKEN_TEST_FIRST_SUFFIX)', 'shared');
        $container->setParameter('env(ACCESS_TOKEN_TEST_SECOND_SUFFIX)', 'shared');
        $container->loadFromExtension('access_token', [
            'managers' => [
                'first' => ['fetcher' => 'first.fetcher', 'cache_key_suffix' => '%env(ACCESS_TOKEN_TEST_FIRST_SUFFIX)%'],
                'second' => ['fetcher' => 'second.fetcher', 'cache_key_suffix' => '%env(ACCESS_TOKEN_TEST_SECOND_SUFFIX)%'],
            ],
        ]);
        $container->register('cache.app', ArrayAdapter::class);
        $container->register('lock.factory', LockFactory::class)->setArguments([new Definition(InMemoryStore::class)]);
        $container->register('first.fetcher', TokenFetcherInterface::class)->setSynthetic(true);
        $container->register('second.fetcher', TokenFetcherInterface::class)->setSynthetic(true);
        $container->setAlias('test.first', 'access_token.manager.first')->setPublic(true);
        $container->setAlias('test.second', 'access_token.manager.second')->setPublic(true);
        $container->compile(true);

        $this->assertNotSame($container->findDefinition('test.first')->getArgument(3), $container->findDefinition('test.second')->getArgument(3));
    }

    #[DataProvider('provideManagerOrders')]
    public function testOAuthFetcherIdsDoNotCollideWithManagerIds(array $names)
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new AccessTokenBundle()->getContainerExtension());
        $container->register('cache.app', ArrayAdapter::class);
        $container->register('lock.factory', LockFactory::class)->setArguments([new Definition(InMemoryStore::class)]);
        $container->register('issuer.client', MockHttpClient::class)->setSynthetic(true);

        $managers = [];
        foreach ($names as $name) {
            $managers[$name]['oauth2'] = [
                'token_endpoint' => 'https://auth.example.com/'.$name,
                'client_id' => 'client',
                'client_secret' => 'secret',
                'http_client' => 'issuer.client',
            ];
            $container->setAlias('test.'.$name, 'access_token.manager.'.$name)->setPublic(true);
        }
        $container->loadFromExtension('access_token', ['managers' => $managers]);
        $container->compile();
        $container->set('issuer.client', new MockHttpClient(static fn (string $method, string $url) => new JsonMockResponse([
            'access_token' => basename($url),
            'token_type' => 'Bearer',
            'expires_in' => 60,
        ])));

        foreach ($names as $name) {
            $manager = $container->get('test.'.$name);
            $this->assertInstanceOf(AccessTokenManager::class, $manager);
            $this->assertSame($name, $manager->getToken()->getValue());
        }
    }

    public static function provideManagerOrders(): iterable
    {
        yield [['partner', 'partner.fetcher']];
        yield [['partner.fetcher', 'partner']];
    }
}
