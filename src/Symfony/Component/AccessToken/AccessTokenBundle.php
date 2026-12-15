<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken;

use Psr\Clock\ClockInterface;
use Symfony\Component\AccessToken\OAuth2\ClientCredentialsTokenFetcher;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Registers access token managers for configured OAuth clients or custom fetchers.
 */
#[RequiredBundle(ServicesBundle::class)]
final class AccessTokenBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return $this->path ??= __DIR__;
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('managers')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->validate()
                            ->ifTrue(static fn (array $manager): bool => (null !== $manager['fetcher']) === isset($manager['oauth2']))
                            ->thenInvalid('Configure either "fetcher" or "oauth2" for each access token manager.')
                        ->end()
                        ->children()
                            ->stringNode('fetcher')
                                ->resolvesAtCompileTime()
                                ->info('The service ID of the token fetcher.')
                                ->defaultNull()
                            ->end()
                            ->arrayNode('oauth2')
                                ->info('Client credentials configuration.')
                                ->children()
                                    ->stringNode('token_endpoint')
                                        ->isRequired()
                                        ->cannotBeEmpty()
                                    ->end()
                                    ->stringNode('base_uri')
                                        ->info('The HTTPS base URI for a root-relative token endpoint.')
                                        ->defaultNull()
                                    ->end()
                                    ->stringNode('client_id')
                                        ->isRequired()
                                        ->cannotBeEmpty()
                                    ->end()
                                    ->stringNode('client_secret')
                                        ->isRequired()
                                    ->end()
                                    ->stringNode('scope')
                                        ->defaultValue('')
                                    ->end()
                                    ->enumNode('client_authentication')
                                        ->resolvesAtCompileTime()
                                        ->values(['client_secret_basic', 'client_secret_post'])
                                        ->defaultValue('client_secret_basic')
                                    ->end()
                                    ->stringNode('http_client')
                                        ->resolvesAtCompileTime()
                                        ->info('The service ID of a client configured for sensitive token requests.')
                                        ->defaultNull()
                                    ->end()
                                ->end()
                            ->end()
                            ->stringNode('cache_pool')
                                ->resolvesAtCompileTime()
                                ->info('The service ID of the cache pool that holds access tokens.')
                                ->defaultValue('cache.access_token')
                                ->cannotBeEmpty()
                            ->end()
                            ->stringNode('lock_factory')
                                ->resolvesAtCompileTime()
                                ->info('The service ID of the lock factory that coordinates renewal.')
                                ->defaultValue('lock.factory')
                                ->cannotBeEmpty()
                            ->end()
                            ->stringNode('cache_key_suffix')
                                ->info('An optional, stable, non-secret suffix for the manager cache key.')
                                ->defaultNull()
                            ->end()
                            ->integerNode('expiry_leeway')
                                ->info('Maximum number of seconds before expiration to attempt renewal.')
                                ->min(0)
                                ->defaultValue(30)
                            ->end()
                            ->floatNode('lock_ttl')
                                ->info('Maximum expected renewal time in seconds, including cache operations.')
                                ->min(0)
                                ->defaultValue(30.0)
                                ->validate()
                                    ->ifTrue(static fn (float $ttl): bool => 0.0 === $ttl || !is_finite($ttl))
                                    ->thenInvalid('The lock duration must be a positive, finite number of seconds.')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        foreach ($config['managers'] as $name => $manager) {
            $pool = $manager['cache_pool'];
            $id = 'access_token.manager.'.$name;
            $fetcher = $manager['fetcher'] ?? $this->registerOAuthFetcher($container, '.access_token.fetcher.'.$name, $manager['oauth2']);

            if ('cache.access_token' === $pool && !$container->has($pool)) {
                $container->setDefinition($pool, (new ChildDefinition('cache.app'))->addTag('cache.pool'));
            }

            $container->register($id, AccessTokenManager::class)
                ->setArguments([
                    '$fetcher' => new Reference($fetcher),
                    '$cache' => new Reference($pool),
                    '$lockFactory' => new Reference($manager['lock_factory']),
                    '$cacheKey' => bin2hex((string) $name).':'.$manager['cache_key_suffix'],
                    '$expiryLeeway' => $manager['expiry_leeway'],
                    '$clock' => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    '$lockTtl' => $manager['lock_ttl'],
                ]);
        }
    }

    private function registerOAuthFetcher(ContainerBuilder $container, string $id, array $config): string
    {
        $client = $config['http_client'] ?? 'access_token.http_client';
        if (null === $config['http_client'] && !$container->has($client)) {
            if (!class_exists(HttpClient::class)) {
                throw new \LogicException('The OAuth access token configuration requires symfony/http-client or a custom HTTP client service.');
            }

            $container->register($client, HttpClientInterface::class)
                ->setFactory([HttpClient::class, 'create'])
                ->setArguments([['max_duration' => 5]]);
        }

        $container->register($id, ClientCredentialsTokenFetcher::class)
            ->setLazy(true)
            ->setArguments([
                '$client' => new Reference($client),
                '$tokenEndpoint' => $config['token_endpoint'],
                '$clientId' => $config['client_id'],
                '$clientSecret' => $config['client_secret'],
                '$scope' => $config['scope'],
                '$useBasicAuth' => 'client_secret_basic' === $config['client_authentication'],
                '$clock' => new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$baseUri' => $config['base_uri'],
            ]);

        return $id;
    }
}
