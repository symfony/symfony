<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory;

use Jose\Component\Core\Algorithm;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\AccessToken\TokenHandlerFactoryInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;

/**
 * AccessTokenFactory creates services for Access Token authentication.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @internal
 */
final class AccessTokenFactory extends AbstractFactory implements StatelessAuthenticatorFactoryInterface
{
    private const PRIORITY = -40;

    private const WELL_KNOWN_PATH = '/.well-known/oauth-protected-resource';

    private const EXTRACTOR_ALIASES = [
        'query_string' => 'security.access_token_extractor.query_string',
        'request_body' => 'security.access_token_extractor.request_body',
        'header' => 'security.access_token_extractor.header',
    ];

    /**
     * The RFC 6750 method each built-in extractor implements, as named by the
     * "bearer_methods_supported" metadata parameter of RFC 9728, Section 2.
     */
    private const BEARER_METHODS = [
        'security.access_token_extractor.header' => 'header',
        'security.access_token_extractor.dpop_header' => 'header',
        'security.access_token_extractor.request_body' => 'body',
        'security.access_token_extractor.query_string' => 'query',
    ];

    /**
     * The token handlers that read nothing of the access token itself, so that the "cnf" claim a
     * sender-constrained token names its key in never reaches the sender constraint: "oidc_user_info"
     * reads the claims a provider answers about the user, "cas" the ticket it validates.
     */
    private const HANDLERS_READING_NOTHING_OF_THE_TOKEN = ['oidc_user_info', 'cas'];

    /**
     * @param array<TokenHandlerFactoryInterface> $tokenHandlerFactories
     */
    public function __construct(private readonly array $tokenHandlerFactories)
    {
        $this->options = [];
        $this->defaultFailureHandlerOptions = [];
        $this->defaultSuccessHandlerOptions = [];
    }

    public function addConfiguration(NodeDefinition $node): void
    {
        parent::addConfiguration($node);

        $node
            ->validate()
                ->always(self::finalizeTokenHandler(...))
            ->end()
        ;

        $builder = $node->children();
        $builder
            ->scalarNode('realm')->defaultNull()->end()
            ->arrayNode('token_extractors', 'token_extractor')
                ->resolvesAtCompileTime()
                ->acceptAndWrap(['string'])
                ->cannotBeEmpty()
                ->defaultValue(['security.access_token_extractor.header'])
                ->scalarPrototype()->end()
            ->end()
            ->arrayNode('token_handler')
                ->example(['id' => 'App\Security\CustomTokenHandler'])
                ->acceptAndWrap(['string'], 'id')

                ->validate()
                    ->always(static function (array $v): array {
                        if (!$v['audience']) {
                            unset($v['audience']);
                        }

                        return $v;
                    })
                ->end()

                ->validate()
                    ->ifTrue(static fn ($v) => \is_array($v) && 1 < \count(array_diff_key($v, ['audience' => true])))
                    ->then(static fn () => throw new InvalidConfigurationException('You cannot configure multiple token handlers.'))
                ->end()

                // "isRequired" must be set otherwise the following custom validation is not called
                ->isRequired()
                ->validate()
                    ->ifTrue(static fn ($v) => \is_array($v) && !array_diff_key($v, ['audience' => true]))
                    ->then(static fn () => throw new InvalidConfigurationException('You must set a token handler.'))
                ->end()
                ->validate()
                    ->ifTrue(static fn ($v) => isset($v['audience']) && !isset($v['id']))
                    ->then(static fn () => throw new InvalidConfigurationException('The "audience" option of "token_handler" can only be used when referencing a token handler with "id"; set it on the "oidc" or "oauth2" token handler instead.'))
                ->end()

                ->children()
                    ->appendFromCallback(function (NodeBuilder $tokenHandlerNodeBuilder) {
                        foreach ($this->tokenHandlerFactories as $factory) {
                            $factory->addConfiguration($tokenHandlerNodeBuilder);
                        }
                    })
                    ->arrayNode('audience')
                        ->info('Identifiers of this resource server, one of which the "aud" of the token must name when "id" references an "oidc" or "oauth2" token handler from "security.token_handlers". A single identifier may be given as a string. Defaults to the "resource" of "resource_metadata" when it is a URL.')
                        ->acceptAndWrap(['string'])
                        ->scalarPrototype()->cannotBeEmpty()->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('resource_metadata')
                ->info('Declaring this node serves the RFC 9728 protected resource metadata document of the firewall at "/.well-known/oauth-protected-resource" and advertises its URL in the "resource_metadata" parameter of the "WWW-Authenticate" header, which is how a client discovers where to get a token this firewall accepts. The route is declared by the "security.route_loader" service, which the application must import. Make sure the route is reachable without a token.')
                ->treatNullLike([])
                ->children()
                    ->scalarNode('resource')
                        ->defaultNull()
                        ->resolvesAtCompileTime()
                        ->info('The resource identifier of this firewall: an HTTPS URL without a fragment (e.g. "https://example.com/api"), read when the container is compiled, or a path (e.g. "/api") resolved against the origin of the request. Its path is inserted after the well-known path, as RFC 9728, Section 3.1 prescribes. Defaults to the origin of the request, which is what a firewall covering a whole application wants.')
                        ->validate()
                            ->ifTrue(static function ($v): bool {
                                if (false === $parts = parse_url((string) $v)) {
                                    return true;
                                }

                                // a path is resolved against the origin the document is served from, as the
                                // default identifier is, so that one value fits every host of the application
                                if (!isset($parts['scheme']) && !isset($parts['host']) && str_starts_with((string) $v, '/')) {
                                    return isset($parts['fragment']);
                                }

                                // RFC 9728, Section 3.1 derives the well-known path from the path
                                // component of this identifier, and the route carrying that path is
                                // declared at build time, so a value parsing as no URL at all leaves
                                // the document and the route disagreeing; its env vars are resolved
                                // before this check, which is why the node resolves at compile time
                                if (!isset($parts['scheme'], $parts['host'])) {
                                    return true;
                                }

                                // a query component is only a SHOULD NOT, which RFC 8707, Section 2
                                // relaxes for the cases that need one, so it is accepted here
                                return isset($parts['fragment']) || !OidcDiscovery::isSecureUrl((string) $v);
                            })
                            ->thenInvalid('The protected resource "resource" identifier must be an HTTPS URL without a fragment, as RFC 9728, Section 1.2 requires, or a path (got %s). A loopback host (localhost, 127.0.0.1, ::1, *.localhost) is accepted over HTTP for local development. The value is read when the container is compiled, so the container must be rebuilt when its env vars change; give a path (e.g. "/v1") to resolve it against the origin of the request instead.')
                        ->end()
                    ->end()
                    ->arrayNode('authorization_servers', 'authorization_server')
                        ->acceptAndWrap(['string'])
                        ->scalarPrototype()->end()
                        ->defaultValue([])
                        ->info('The issuer identifiers of the authorization servers issuing the access tokens this firewall accepts (e.g. "https://accounts.example.com"). This is what tells a client holding no token where to go and get one. Defaults to the issuers of the "oidc" or "oauth2" token handler.')
                    ->end()
                    ->scalarNode('jwks_uri')
                        ->defaultNull()
                        ->info('URL of the JWK Set holding the keys this resource signs its own responses with. Unrelated to the keys the access tokens are verified against, which belong to the authorization server.')
                    ->end()
                    ->arrayNode('scopes_supported', 'scope')
                        ->acceptAndWrap(['string'])
                        ->scalarPrototype()->end()
                        ->defaultValue([])
                        ->info('The scope values this resource uses, one entry per scope.')
                    ->end()
                    ->arrayNode('bearer_methods_supported', 'bearer_method')
                        ->acceptAndWrap(['string'])
                        ->enumPrototype()->values(['header', 'body', 'query'])->end()
                        ->defaultValue([])
                        ->info('The ways this resource accepts to be handed a bearer token, among "header", "body" and "query" (RFC 6750, Sections 2.1 to 2.3). Deduced from "token_extractors" when left empty; set it explicitly when a custom extractor makes that deduction incomplete.')
                    ->end()
                    ->scalarNode('resource_name')
                        ->defaultNull()
                        ->info('Human-readable name of this resource, meant to be displayed to the end user.')
                    ->end()
                    ->scalarNode('resource_documentation')
                        ->defaultNull()
                        ->info('URL of the developer documentation of this resource.')
                    ->end()
                    ->scalarNode('resource_policy_uri')
                        ->defaultNull()
                        ->info('URL of the policy telling how the client may use the data this resource exposes.')
                    ->end()
                    ->scalarNode('resource_tos_uri')
                        ->defaultNull()
                        ->info('URL of the terms of service of this resource.')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('dpop')
                ->canBeEnabled()
                ->info('Accepts only the access tokens bound to a key the request proves it holds (DPoP), presented under the "DPoP" scheme.')
                ->children()
                    ->arrayNode('algorithms', 'algorithm')
                        ->info('The algorithms a proof may be signed with, announced in the challenge. "PS256", "PS384" and "PS512" need the GMP or BCMath extension.')
                        ->defaultValue(['ES256', 'RS256'])
                        ->requiresAtLeastOneElement()
                        ->scalarPrototype()->cannotBeEmpty()->end()
                    ->end()
                    ->scalarNode('cache')
                        ->resolvesAtCompileTime()
                        ->info('The cache pool proofs are remembered in to refuse a replay, shared by all the instances of the application.')
                        ->defaultValue('cache.security')
                        ->cannotBeEmpty()
                    ->end()
                    ->integerNode('proof_lifetime')
                        ->info('How long a proof is accepted after its "iat", in seconds.')
                        ->defaultValue(60)
                        ->min(1)
                    ->end()
                    ->integerNode('allowed_time_drift')
                        ->info('Allowed time drift in seconds for the "iat" of a proof, both ways.')
                        ->defaultValue(5)
                        ->min(0)
                    ->end()
                ->end()
            ->end()
        ;
    }

    public function addTokenHandlersConfiguration(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->validate()
                ->always(static function (array $v): array {
                    $tokenHandlers = $v['token_handlers'] ?? [];

                    foreach ($v['firewalls'] ?? [] as $firewallName => $firewall) {
                        if (!isset($firewall['access_token']['token_handler']['id'])) {
                            continue;
                        }

                        $handlerId = $firewall['access_token']['token_handler']['id'];
                        $audience = $firewall['access_token']['token_handler']['audience'] ?? [];

                        if (!isset($tokenHandlers[$handlerId])) {
                            if ($audience) {
                                throw new InvalidConfigurationException(\sprintf('Invalid firewall "%s": token handler "%s" is not defined in "security.token_handlers", and a custom token handler service cannot configure an "audience".', $firewallName, $handlerId));
                            }

                            continue;
                        }

                        $tokenHandler = $tokenHandlers[$handlerId];
                        $type = array_key_first($tokenHandler);

                        if ($audience) {
                            if ('oidc' !== $type && 'oauth2' !== $type) {
                                throw new InvalidConfigurationException(\sprintf('The "audience" option of the "%s" firewall cannot be used with the "%s" token handler: only the "oidc" and "oauth2" token handlers check an audience.', $firewallName, $handlerId));
                            }

                            $tokenHandler[$type]['audience'] = $audience;
                        }

                        if (\is_array($tokenHandler[$type])) {
                            // what discovery returns does not depend on the audience, so the firewalls share its cache entries
                            $tokenHandler[$type]['discovery_cache_prefix'] = 'security.token_handlers.'.$handlerId;
                        }

                        $firewall['access_token']['token_handler'] = $tokenHandler;

                        try {
                            $v['firewalls'][$firewallName]['access_token'] = self::finalizeTokenHandler($firewall['access_token'], true);
                        } catch (\InvalidArgumentException $e) {
                            throw new InvalidConfigurationException(\sprintf('Invalid firewall "%s": %s', $firewallName, $e->getMessage()), 0, $e);
                        }
                    }

                    return $v;
                })
            ->end()
            ->children()
                ->arrayNode('token_handlers', 'token_handler')
                    ->info('Reusable token handlers that "access_token" firewalls can reference by name.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->prototype('array')
                        ->acceptAndWrap(['string'], 'id')
                        ->validate()
                            ->ifTrue(static fn ($v) => \is_array($v) && 1 < \count($v))
                            ->then(static fn () => throw new InvalidConfigurationException('You cannot configure multiple token handlers.'))
                        ->end()
                        ->validate()
                            ->ifTrue(static fn ($v) => \is_array($v) && !$v)
                            ->then(static fn () => throw new InvalidConfigurationException('You must set a token handler.'))
                        ->end()
                        ->validate()
                            ->ifTrue(static fn ($v) => (bool) ($v['oidc']['audience'] ?? $v['oauth2']['audience'] ?? []))
                            ->then(static fn () => throw new \InvalidArgumentException('The "audience" option cannot be set on a reusable token handler, because it would then win over the "resource" of every firewall referencing it. Set it on the firewall instead, or let it default to the "resource" of its "resource_metadata".'))
                        ->end()
                        ->children()
                            ->appendFromCallback(function (NodeBuilder $tokenHandlerNodeBuilder) {
                                foreach ($this->tokenHandlerFactories as $factory) {
                                    $factory->addConfiguration($tokenHandlerNodeBuilder);
                                }
                            })
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    public function getPriority(): int
    {
        return self::PRIORITY;
    }

    public function getKey(): string
    {
        return 'access_token';
    }

    public function createAuthenticator(ContainerBuilder $container, string $firewallName, array $config, ?string $userProviderId): string
    {
        $successHandler = isset($config['success_handler']) ? new Reference($this->createAuthenticationSuccessHandler($container, $firewallName, $config)) : null;
        $failureHandler = isset($config['failure_handler']) ? new Reference($this->createAuthenticationFailureHandler($container, $firewallName, $config)) : null;
        $authenticatorId = \sprintf('security.authenticator.access_token.%s', $firewallName);
        $senderConstraintId = $this->createSenderConstraint($container, $firewallName, $config['dpop'], array_keys($config['token_handler'])[0]);
        $extractorId = $this->createExtractor($container, $firewallName, $config['token_extractors'], null !== $senderConstraintId);
        $tokenHandlerId = $this->createTokenHandler($container, $firewallName, $config['token_handler'], $userProviderId);

        $container
            ->setDefinition($authenticatorId, new ChildDefinition('security.authenticator.access_token'))
            ->replaceArgument(0, new Reference($tokenHandlerId))
            ->replaceArgument(1, new Reference($extractorId))
            ->replaceArgument(2, $userProviderId ? new Reference($userProviderId) : null)
            ->replaceArgument(3, $successHandler)
            ->replaceArgument(4, $failureHandler)
            ->replaceArgument(5, $config['realm'])
            ->replaceArgument(6, $resourceMetadataUri = isset($config['resource_metadata']) ? $this->createResourceMetadata($container, $firewallName, $config['resource_metadata'], $config['token_extractors'], $config['dpop'], $config['token_handler']) : null)
            ->replaceArgument(7, $senderConstraintId ? new Reference($senderConstraintId) : null)
        ;

        $this->createFallbackAccessDeniedHandler($container, $firewallName, $config['realm'], $resourceMetadataUri, $senderConstraintId);

        return $authenticatorId;
    }

    /**
     * Registers the access denied handler the firewall falls back on, unless it configures one of its own,
     * so that a denial caused by a missing scope gets the RFC 6750 §3.1 "insufficient_scope" challenge.
     */
    private function createFallbackAccessDeniedHandler(ContainerBuilder $container, string $firewallName, ?string $realm, ?string $resourceMetadataUri, ?string $senderConstraintId): void
    {
        $container
            ->setDefinition(\sprintf('security.fallback_access_denied_handler.%s', $firewallName), new ChildDefinition('security.access_token.access_denied_handler'))
            ->replaceArgument(0, $realm)
            ->replaceArgument(2, $resourceMetadataUri)
            ->replaceArgument(3, $senderConstraintId ? new Reference($senderConstraintId) : null)
        ;
    }

    /**
     * Registers what a request has to prove possession of for the access token it presents to be accepted,
     * and returns its service id; null when the firewall accepts bearer tokens, which is the default.
     *
     * @param string $tokenHandler The key of the configured token handler, which decides whether a bound
     *                             token can be recognized for one at all
     */
    private function createSenderConstraint(ContainerBuilder $container, string $firewallName, array $config, string $tokenHandler): ?string
    {
        if (!$config['enabled']) {
            return null;
        }

        if (!ContainerBuilder::willBeAvailable('web-token/jwt-library', Algorithm::class, ['symfony/security-bundle'])) {
            throw new InvalidConfigurationException('You cannot use the "dpop" option since "web-token/jwt-library" is not installed. Try running "composer require web-token/jwt-library".');
        }

        if (\in_array($tokenHandler, self::HANDLERS_READING_NOTHING_OF_THE_TOKEN, true)) {
            throw new InvalidConfigurationException(\sprintf('The "dpop" option of the "%s" firewall cannot be used with the "%s" token handler: an access token bound to a key names it in its own "cnf" claim (RFC 7800, Section 3.1), which this handler never reads, so every request would be refused. Use the "oidc" or the "oauth2" token handler, or one of your own putting the claims of the token on the user badge.', $firewallName, $tokenHandler));
        }

        $senderConstraintId = \sprintf('security.authenticator.access_token.sender_constraint.dpop.%s', $firewallName);
        $container
            ->setDefinition($senderConstraintId, new ChildDefinition('security.authenticator.access_token.sender_constraint.dpop'))
            ->replaceArgument(0, (new ChildDefinition('security.access_token_handler.oidc.signature'))->replaceArgument(0, $config['algorithms']))
            ->replaceArgument(1, new Reference($config['cache']))
            ->replaceArgument(3, $config['proof_lifetime'])
            ->replaceArgument(4, $config['allowed_time_drift'])
        ;

        return $senderConstraintId;
    }

    /**
     * @param array<string> $extractors
     * @param bool          $senderConstrained Whether the tokens of this firewall are bound to what the request has to
     *                                         prove possession of, which changes what the "header" extractor reads:
     *                                         RFC 9449, Section 7.1 presents a bound token under the "DPoP" scheme
     */
    private function createExtractor(ContainerBuilder $container, string $firewallName, array $extractors, bool $senderConstrained = false): string
    {
        $aliases = self::EXTRACTOR_ALIASES;
        if ($senderConstrained) {
            // the header extractor of such a firewall reads the scheme a bound token is presented under,
            // whether it was named by its alias or by the service id the default carries
            $aliases['header'] = $aliases[self::EXTRACTOR_ALIASES['header']] = 'security.access_token_extractor.dpop_header';
        }

        $extractors = \array_map(static fn ($extractor) => $aliases[$extractor] ?? $extractor, $extractors);

        if (1 === \count($extractors)) {
            return current($extractors);
        }
        $extractorId = \sprintf('security.authenticator.access_token.chain_extractor.%s', $firewallName);
        $container
            ->setDefinition($extractorId, new ChildDefinition('security.authenticator.access_token.chain_extractor'))
            ->replaceArgument(0, \array_map(static fn (string $extractorId): Reference => new Reference($extractorId), $extractors))
        ;

        return $extractorId;
    }

    /**
     * Registers the RFC 9728 metadata document of the firewall and the route serving it,
     * and returns the URL to advertise for it in the "WWW-Authenticate" header.
     *
     * @param array<string> $extractors
     */
    private function createResourceMetadata(ContainerBuilder $container, string $firewallName, array $config, array $extractors, array $dpop, array $tokenHandler): string
    {
        $parts = null === $config['resource'] ? [] : parse_url($config['resource']);

        // RFC 9728, Section 3.1: the well-known path is inserted between the host component
        // and the path and query components, the terminating slash of the host removed first;
        // an identifier that pins no origin leaves the URL to be resolved against the request
        $origin = isset($parts['host']) ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : '';
        $path = self::WELL_KNOWN_PATH.rtrim($parts['path'] ?? '', '/');
        $uri = $origin.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');

        $paths = $container->hasParameter('security.access_token.resource_metadata_paths') ? (array) $container->getParameter('security.access_token.resource_metadata_paths') : [];
        $paths[$firewallName] = $path;
        $container->setParameter('security.access_token.resource_metadata_paths', $paths);

        // every parameter the firewall configuration already carries is derived from it, so
        // that the document keeps describing what the firewall enforces instead of a copy of
        // it kept in sync by hand; a protocol feature added later derives its own the same way
        $issuers = $tokenHandler['oidc']['issuers'] ?? (isset($tokenHandler['oauth2']['issuer']) ? [$tokenHandler['oauth2']['issuer']] : []);
        $metadata = [
            'resource' => $config['resource'],
            'authorization_servers' => $config['authorization_servers'] ?: $issuers,
            'jwks_uri' => $config['jwks_uri'],
            'scopes_supported' => $config['scopes_supported'],
            'bearer_methods_supported' => $config['bearer_methods_supported'] ?: $this->createBearerMethods($extractors),
            'resource_name' => $config['resource_name'],
            'resource_documentation' => $config['resource_documentation'],
            'resource_policy_uri' => $config['resource_policy_uri'],
            'resource_tos_uri' => $config['resource_tos_uri'],
            'dpop_signing_alg_values_supported' => $dpop['enabled'] ? $dpop['algorithms'] : null,
            'dpop_bound_access_tokens_required' => $dpop['enabled'] ?: null,
        ];

        $controller = $container->getDefinition('security.authenticator.access_token.protected_resource_metadata_controller');
        // RFC 9728, Section 3.2: a metadata parameter with zero values is omitted
        $controller->replaceArgument(0, $controller->getArgument(0) + [$firewallName => array_filter($metadata, static fn ($value): bool => null !== $value && [] !== $value)]);

        return $uri;
    }

    /**
     * @param array<string> $extractors
     *
     * @return array<string>
     */
    private function createBearerMethods(array $extractors): array
    {
        $methods = [];
        foreach ($extractors as $extractor) {
            // a custom extractor implements a method this configuration cannot name, so it
            // contributes nothing rather than making the document claim something wrong
            if (null !== $method = self::BEARER_METHODS[self::EXTRACTOR_ALIASES[$extractor] ?? $extractor] ?? null) {
                $methods[$method] = $method;
            }
        }

        return array_values($methods);
    }

    private function createTokenHandler(ContainerBuilder $container, string $firewallName, array $config, ?string $userProviderId): string
    {
        $key = array_keys($config)[0];
        $id = \sprintf('security.access_token_handler.%s', $firewallName);

        if ($container->hasDefinition($id)) {
            // a firewall named e.g. "oidc" must not replace the abstract definition of that handler
            $id = '.'.$id;
        }

        foreach ($this->tokenHandlerFactories as $factory) {
            if ($key !== $factory->getKey()) {
                continue;
            }

            $factory->create($container, $id, $config[$key], $userProviderId);
        }

        return $id;
    }

    /**
     * @param bool $referenced Whether the token handler comes from "security.token_handlers", which moves its "audience" to the firewall
     */
    private static function finalizeTokenHandler(array $config, bool $referenced = false): array
    {
        $resource = $config['resource_metadata']['resource'] ?? null;
        $defaultAudience = null !== $resource && !str_starts_with($resource, '/') ? [$resource] : [];

        if (isset($config['token_handler']['oidc'])) {
            $config['token_handler']['oidc']['audience'] = $config['token_handler']['oidc']['audience'] ?: $defaultAudience;

            if (!$config['token_handler']['oidc']['audience']) {
                throw new \InvalidArgumentException($referenced ? 'You must set the "audience" of "token_handler" when the "resource" of "resource_metadata" is not a URL.' : 'You must set the "audience" of the "oidc" token handler when the "resource" of "resource_metadata" is not a URL.');
            }
        } elseif (isset($config['token_handler']['oauth2'])) {
            $config['token_handler']['oauth2']['audience'] = $config['token_handler']['oauth2']['audience'] ?: $defaultAudience;

            if ($config['token_handler']['oauth2']['response_signature']['enabled'] && (null === $config['token_handler']['oauth2']['issuer'] || !$config['token_handler']['oauth2']['audience'])) {
                throw new \InvalidArgumentException($referenced ? 'You must set the "audience" of "token_handler" when the "oauth2" token handler enables "response_signature": RFC 9701 §5 makes "aud" a mandatory claim of the response.' : 'The "issuer" and "audience" options of the "oauth2" token handler are required when "response_signature" is enabled: RFC 9701 §5 makes "iss" and "aud" mandatory claims of the response.');
            }
        }

        return $config;
    }
}
