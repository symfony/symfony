<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\DependencyInjection;

use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\AbstractFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\AccessTokenFactory;
use Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory\AuthenticatorFactoryInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;
use Symfony\Component\Security\Http\Authentication\ExposeSecurityLevel;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Session\SessionAuthenticationStrategy;

/**
 * SecurityExtension configuration structure.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class MainConfiguration implements ConfigurationInterface
{
    /** @internal */
    public const STRATEGY_AFFIRMATIVE = 'affirmative';
    /** @internal */
    public const STRATEGY_CONSENSUS = 'consensus';
    /** @internal */
    public const STRATEGY_UNANIMOUS = 'unanimous';
    /** @internal */
    public const STRATEGY_PRIORITY = 'priority';

    /**
     * @param array<AuthenticatorFactoryInterface> $factories
     */
    public function __construct(
        private array $factories,
        private array $userProviderFactories,
    ) {
    }

    /**
     * Generates the configuration tree builder.
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tb = new TreeBuilder('security');
        $rootNode = $tb->getRootNode();

        $rootNode
            ->docUrl('https://symfony.com/doc/{version:major}.{version:minor}/reference/configuration/security.html', 'symfony/security-bundle')
            ->children()
                ->scalarNode('access_denied_url')->defaultNull()->example('/foo/error403')->end()
                ->integerNode('recent_authentication_lifetime')
                    ->min(1)
                    ->defaultValue(2 * 3600)
                    ->info('Number of seconds an interactive authentication keeps granting IS_AUTHENTICATED_RECENTLY. Use it to make sensitive actions require the user to authenticate again.')
                    ->example('600')
                ->end()
                ->integerNode('very_recent_authentication_lifetime')
                    ->min(1)
                    ->defaultValue(5 * 60)
                    ->info('Number of seconds an interactive authentication keeps granting IS_AUTHENTICATED_VERY_RECENTLY, a stricter bar than IS_AUTHENTICATED_RECENTLY for the most sensitive actions.')
                    ->example('60')
                ->end()
                ->enumNode('session_fixation_strategy')
                    ->values([SessionAuthenticationStrategy::NONE, SessionAuthenticationStrategy::MIGRATE, SessionAuthenticationStrategy::INVALIDATE])
                    ->defaultValue(SessionAuthenticationStrategy::MIGRATE)
                ->end()
                ->enumNode('expose_security_errors')
                    ->resolvesAtCompileTime()
                    ->enumFqcn(ExposeSecurityLevel::class)
                    ->cannotBeEmpty()
                    ->defaultValue(ExposeSecurityLevel::None)
                ->end()
                ->booleanNode('normalize_backed_enum_attributes')
                    ->info('Pass string-backed enum attributes to the voters as their value.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('erase_credentials')
                    ->defaultTrue()
                    ->setDeprecated('symfony/security-bundle', '8.1', 'Setting the "%path%.%node%" configuration option is deprecated. It will be removed in Symfony 9.0, as the "eraseCredentials()" method was removed in Symfony 8.0.')
                ->end()
                ->arrayNode('access_decision_manager')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('strategy')
                            ->resolvesAtCompileTime()
                            ->values($this->getAccessDecisionStrategies())
                        ->end()
                        ->scalarNode('service')->resolvesAtCompileTime()->end()
                        ->scalarNode('strategy_service')->resolvesAtCompileTime()->end()
                        ->booleanNode('allow_if_all_abstain')->resolvesAtCompileTime()->defaultFalse()->end()
                        ->booleanNode('allow_if_equal_granted_denied')->resolvesAtCompileTime()->defaultTrue()->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn ($v) => isset($v['strategy'], $v['service']))
                        ->thenInvalid('"strategy" and "service" cannot be used together.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn ($v) => isset($v['strategy'], $v['strategy_service']))
                        ->thenInvalid('"strategy" and "strategy_service" cannot be used together.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn ($v) => isset($v['service'], $v['strategy_service']))
                        ->thenInvalid('"service" and "strategy_service" cannot be used together.')
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn ($v) => $v['normalize_backed_enum_attributes'] && isset($v['access_decision_manager']['service']))
                ->thenInvalid('"normalize_backed_enum_attributes" cannot be used with a custom "access_decision_manager.service".')
            ->end()
        ;

        $this->addPasswordHashersSection($rootNode);
        $this->addProvidersSection($rootNode);
        $this->addTokenHandlersSection($rootNode, $this->factories);
        $this->addFirewallsSection($rootNode, $this->factories);
        $this->addAccessControlSection($rootNode);
        $this->addRoleHierarchySection($rootNode);
        $this->addResetPasswordSection($rootNode);

        return $tb;
    }

    /**
     * @param array<AuthenticatorFactoryInterface> $factories
     */
    private function addTokenHandlersSection(ArrayNodeDefinition $rootNode, array $factories): void
    {
        foreach ($factories as $factory) {
            if ($factory instanceof AccessTokenFactory) {
                $factory->addTokenHandlersConfiguration($rootNode);
            }
        }
    }

    private function addRoleHierarchySection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('role_hierarchy', 'role')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('id')
                    ->prototype('array')
                        ->performNoDeepMerging()
                        ->beforeNormalization()->ifString()->then(static fn ($v) => preg_split('/\s*,\s*/', $v))->end()
                        ->prototype('scalar')->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    private function addAccessControlSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('access_control', 'rule')
                    ->cannotBeOverwritten()
                    ->prototype('array')
                        ->beforeNormalization()
                            ->ifArray()
                            ->then(static function (array $v) {
                                if (isset($v['roles'], $v['allow_if']) || isset($v['role'], $v['allow_if'])) {
                                    trigger_deprecation('symfony/security-bundle', '8.2', 'Configuring both an access control rule "allow_if" and "roles" is deprecated, update "allow_if" instead.');
                                }

                                return $v;
                            })
                        ->end()
                        ->children()
                            ->scalarNode('request_matcher')->resolvesAtCompileTime()->defaultNull()->end()
                            ->scalarNode('requires_channel')->defaultNull()->end()
                            ->scalarNode('path')
                                ->defaultNull()
                                ->info('Use the urldecoded format.')
                                ->example('^/path to resource/')
                            ->end()
                            ->scalarNode('host')->defaultNull()->end()
                            ->integerNode('port')->resolvesAtCompileTime()->defaultNull()->end()
                            ->arrayNode('ips', 'ip')
                                ->acceptAndWrap(['string'])
                                ->prototype('scalar')->end()
                            ->end()
                            ->arrayNode('request_attributes')
                                ->info('The request attributes to match, like "_controller" or "_format": each value is a regular expression.')
                                ->normalizeKeys(false)
                                ->useAttributeAsKey('key')
                                ->prototype('scalar')->end()
                            ->end()
                            ->arrayNode('attributes', 'attribute')
                                ->setDeprecated('symfony/security-bundle', '8.3', 'Configuring an access control rule with "attributes" is deprecated, use "request_attributes" instead.')
                                ->normalizeKeys(false)
                                ->useAttributeAsKey('key')
                                ->prototype('scalar')->end()
                            ->end()
                            ->scalarNode('route')->defaultNull()->end()
                            ->arrayNode('methods', 'method')
                                ->resolvesAtCompileTime()
                                ->beforeNormalization()->ifString()->then(static fn ($v) => preg_split('/\s*,\s*/', $v))->end()
                                ->prototype('scalar')->end()
                            ->end()
                            ->stringNode('is_granted')
                                ->defaultNull()
                                ->cannotBeEmpty()
                                ->info('The attribute the user must be granted, like a role or "IS_AUTHENTICATED_FULLY".')
                            ->end()
                            ->scalarNode('allow_if')
                                ->beforeNormalization()->ifTrue(static fn ($v) => \is_bool($v))->then(static fn ($v) => $v ? 'true' : 'false')->end()
                                ->defaultNull()
                            ->end()
                            ->arrayNode('roles', 'role')
                                ->setDeprecated('symfony/security-bundle', '8.3', 'Configuring an access control rule with "roles" is deprecated, use "is_granted" for a single attribute, or "allow_if" otherwise.')
                                ->beforeNormalization()->ifString()->then(static fn ($v) => preg_split('/\s*,\s*/', $v))->end()
                                ->prototype('scalar')->end()
                                ->validate()
                                    ->ifTrue(static fn (array $v) => \count($v) > 1)
                                    ->then(static function (array $v) {
                                        trigger_deprecation('symfony/security-bundle', '8.2', 'Configuring an access control rule with many "roles" is deprecated, use "allow_if" or role hierarchy instead.');

                                        return $v;
                                    })
                                ->end()
                            ->end()
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v) => null !== $v['is_granted'] && str_contains(preg_replace('/\([^()]*\)/', '', $v['is_granted']), ','))
                            ->thenInvalid('The "is_granted" option of an access control rule takes a single attribute, use "allow_if" or role hierarchy for many.')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v) => null !== $v['is_granted'] && $v['roles'])
                            ->thenInvalid('The "is_granted" and "roles" options of an access control rule cannot be used together, use "is_granted" only.')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v) => null !== $v['is_granted'] && null !== $v['allow_if'])
                            ->thenInvalid('The "is_granted" and "allow_if" options of an access control rule cannot be used together, call "is_granted()" in the "allow_if" expression instead.')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v) => $v['request_attributes'] && $v['attributes'])
                            ->thenInvalid('The "request_attributes" and "attributes" options of an access control rule cannot be used together, use "request_attributes" only.')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    /**
     * @param array<AuthenticatorFactoryInterface> $factories
     */
    private function addFirewallsSection(ArrayNodeDefinition $rootNode, array $factories): void
    {
        $firewallNodeBuilder = $rootNode
            ->children()
                ->arrayNode('firewalls', 'firewall')
                    ->isRequired()
                    ->requiresAtLeastOneElement()
                    ->disallowNewKeysInSubsequentConfigs()
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->prototype('array')
                        ->children()
        ;

        $firewallNodeBuilder
            ->scalarNode('pattern')
                ->resolvesAtCompileTime()
                ->beforeNormalization()
                    ->ifArray()
                    ->then(static fn ($v) => \sprintf('(?:%s)', implode('|', $v)))
                ->end()
            ->end()
            ->scalarNode('host')->end()
            ->arrayNode('methods')
                ->resolvesAtCompileTime()
                ->beforeNormalization()->ifString()->then(static fn ($v) => preg_split('/\s*,\s*/', $v))->end()
                ->prototype('scalar')->end()
            ->end()
            ->booleanNode('security')->resolvesAtCompileTime()->defaultTrue()->end()
            ->scalarNode('user_checker')
                ->resolvesAtCompileTime()
                ->defaultValue('security.user_checker')
                ->treatNullLike('security.user_checker')
                ->info('The UserChecker to use when authenticating users in this firewall.')
            ->end()
            ->booleanNode('user_checker_on_refresh')
                ->resolvesAtCompileTime()
                ->defaultFalse()
                ->info('Whether to run this firewall\'s UserChecker again when the user is refreshed from the session, so that an account disabled during the session is rejected on the next request. It then runs on every request of this firewall, so enable it only if that checker is safe to call that often.')
            ->end()
            ->scalarNode('request_matcher')->resolvesAtCompileTime()->end()
            ->scalarNode('access_denied_url')->end()
            ->scalarNode('access_denied_handler')->resolvesAtCompileTime()->end()
            ->scalarNode('entry_point')
                ->resolvesAtCompileTime()
                ->info(\sprintf('An enabled authenticator name or a service id that implements "%s".', AuthenticationEntryPointInterface::class))
            ->end()
            ->scalarNode('entry_point_path')
                ->info('A path, an absolute URL or a route name to redirect anonymous users to when they need to authenticate.')
            ->end()
            ->scalarNode('re_authentication_entry_point')
                ->resolvesAtCompileTime()
                ->info(\sprintf('An enabled authenticator name or a service id implementing "%s", started when the vote denying access asks for a re-authentication. Defaults to the firewall entry point when it implements this interface.', ReAuthenticationEntryPointInterface::class))
            ->end()
            ->scalarNode('provider')->resolvesAtCompileTime()->end()
            ->booleanNode('stateless')->resolvesAtCompileTime()->defaultFalse()->end()
            ->booleanNode('lazy')->resolvesAtCompileTime()->defaultFalse()->end()
            ->scalarNode('context')->resolvesAtCompileTime()->cannotBeEmpty()->end()
            ->arrayNode('logout')
                ->treatTrueLike([])
                ->canBeUnset()
                ->beforeNormalization()
                    ->ifArray()
                    ->then(static function ($v) {
                        if (isset($v['csrf_token_manager'])) {
                            $v['enable_csrf'] ??= true;
                        } elseif ($v['enable_csrf'] ?? false) {
                            $v['csrf_token_manager'] = 'security.csrf.token_manager';
                        }

                        return $v;
                    })
                ->end()
                ->children()
                    ->booleanNode('enable_csrf')->resolvesAtCompileTime()->defaultNull()->end()
                    ->scalarNode('csrf_token_id')->defaultValue('logout')->end()
                    ->scalarNode('csrf_parameter')->defaultValue('_csrf_token')->end()
                    ->scalarNode('csrf_token_manager')->resolvesAtCompileTime()->end()
                    ->scalarNode('path')->resolvesAtCompileTime()->defaultValue('/logout')->end()
                    ->scalarNode('target')->defaultValue('/')->end()
                    ->booleanNode('invalidate_session')->resolvesAtCompileTime()->defaultTrue()->end()
                    ->arrayNode('clear_site_data')
                        ->performNoDeepMerging()
                        ->beforeNormalization()->ifString()->then(static fn ($v) => $v ? \array_map('trim', explode(',', $v)) : [])->end()
                        ->enumPrototype()
                            ->values([
                                '*', 'cache', 'cookies', 'storage', 'clientHints', 'executionContexts', 'prefetchCache', 'prerenderCache',
                            ])
                        ->end()
                    ->end()
                ->end()
                ->children()
                    ->arrayNode('delete_cookies', 'delete_cookie')
                        ->normalizeKeys(false)
                        ->acceptAndWrap(['string'])
                        ->beforeNormalization()
                            ->ifArray()
                            ->then(static fn ($v) => \array_map(static fn ($v) => \is_string($v) ? ['name' => $v] : $v, $v))
                        ->end()
                        ->useAttributeAsKey('name')
                        ->prototype('array')
                            ->children()
                                ->scalarNode('path')->defaultNull()->end()
                                ->scalarNode('domain')->defaultNull()->end()
                                ->scalarNode('secure')->defaultFalse()->end()
                                ->scalarNode('samesite')->defaultNull()->end()
                                ->scalarNode('partitioned')->defaultFalse()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('switch_user')
                ->canBeUnset()
                ->beforeNormalization()
                    ->ifArray()
                    ->then(static function ($v) {
                        if (isset($v['csrf_token_manager'])) {
                            $v['enable_csrf'] ??= true;
                        } elseif ($v['enable_csrf'] ?? false) {
                            $v['csrf_token_manager'] = 'security.csrf.token_manager';
                        }

                        return $v;
                    })
                ->end()
                ->children()
                    ->scalarNode('provider')->resolvesAtCompileTime()->end()
                    ->scalarNode('parameter')->defaultValue('_switch_user')->end()
                    ->scalarNode('role')->defaultValue('ROLE_ALLOWED_TO_SWITCH')->end()
                    ->scalarNode('target_route')->defaultValue(null)->end()
                    ->scalarNode('path')
                        ->defaultNull()
                        ->cannotBeEmpty()
                        ->info('Restrict user switching to this path (a path or route name). Declaring the route POST-only is up to the application. The parameter is no longer read from the request headers in this mode.')
                    ->end()
                    ->booleanNode('enable_csrf')->resolvesAtCompileTime()->defaultNull()->end()
                    ->scalarNode('csrf_token_id')->defaultValue('switch_user')->end()
                    ->scalarNode('csrf_parameter')->defaultValue('_csrf_token')->end()
                    ->scalarNode('csrf_token_manager')->resolvesAtCompileTime()->end()
                ->end()
            ->end()
            ->arrayNode('required_badges', 'required_badge')
                ->info('A list of badges that must be present on the authenticated passport.')
                ->validate()
                    ->always()
                    ->then(static function ($requiredBadges) {
                        return \array_map(static function ($requiredBadge) {
                            if (class_exists($requiredBadge)) {
                                return $requiredBadge;
                            }

                            if (!str_contains($requiredBadge, '\\')) {
                                $fqcn = 'Symfony\Component\Security\Http\Authenticator\Passport\Badge\\'.$requiredBadge;
                                if (class_exists($fqcn)) {
                                    return $fqcn;
                                }
                            }

                            throw new InvalidConfigurationException(\sprintf('Undefined security Badge class "%s" set in "security.firewall.required_badges".', $requiredBadge));
                        }, $requiredBadges);
                    })
                ->end()
                ->prototype('scalar')->end()
            ->end()
        ;

        $abstractFactoryKeys = [];
        foreach ($factories as $factory) {
            $name = str_replace('-', '_', $factory->getKey());
            $factoryNode = $firewallNodeBuilder->arrayNode($name)
                ->canBeUnset()
            ;

            if ($factory instanceof AbstractFactory) {
                $abstractFactoryKeys[] = $name;
            }

            $factory->addConfiguration($factoryNode);
        }

        // check for unreachable check paths
        $firewallNodeBuilder
            ->end()
            ->validate()
                ->ifTrue(static fn ($v) => $v['security'] && isset($v['pattern']) && !isset($v['request_matcher']))
                ->then(static function ($firewall) use ($abstractFactoryKeys) {
                    foreach ($abstractFactoryKeys as $k) {
                        if (!isset($firewall[$k]['check_path'])) {
                            continue;
                        }

                        if (str_contains($firewall[$k]['check_path'], '/') && !preg_match('#'.$firewall['pattern'].'#', $firewall[$k]['check_path'])) {
                            throw new \LogicException(\sprintf('The check_path "%s" for login method "%s" is not matched by the firewall pattern "%s".', $firewall[$k]['check_path'], $k, $firewall['pattern']));
                        }
                    }

                    return $firewall;
                })
            ->end()
            ->validate()
                ->ifTrue(static fn ($v) => isset($v['entry_point'], $v['entry_point_path']))
                ->thenInvalid('"entry_point" and "entry_point_path" cannot be used together.')
            ->end()
        ;
    }

    private function addProvidersSection(ArrayNodeDefinition $rootNode): void
    {
        $providerNodeBuilder = $rootNode
            ->children()
                ->arrayNode('providers', 'provider')
                    ->example([
                        'my_memory_provider' => [
                            'memory' => [
                                'users' => [
                                    'foo' => ['password' => 'foo', 'roles' => 'ROLE_USER'],
                                    'bar' => ['password' => 'bar', 'roles' => '[ROLE_USER, ROLE_ADMIN]'],
                                ],
                            ],
                        ],
                        'my_entity_provider' => ['entity' => ['class' => 'SecurityBundle:User', 'property' => 'username']],
                    ])
                    ->requiresAtLeastOneElement()
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->prototype('array')
        ;

        $providerNodeBuilder
            ->children()
                ->scalarNode('id')->resolvesAtCompileTime()->end()
                ->arrayNode('chain')
                    ->children()
                        ->arrayNode('providers', 'provider')
                            ->resolvesAtCompileTime()
                            ->beforeNormalization()->ifString()->then(static fn ($v) => preg_split('/\s*,\s*/', $v))->end()
                            ->prototype('scalar')->end()
                        ->end()
                    ->end()
                ->end()
                ->appendFromCallback(function (NodeBuilder $builder) {
                    foreach ($this->userProviderFactories as $factory) {
                        $name = str_replace('-', '_', $factory->getKey());
                        $factoryNode = $builder->arrayNode($name)->canBeUnset();

                        $factory->addConfiguration($factoryNode);
                    }
                })
            ->end()
            ->validate()
                ->ifTrue(static fn ($v) => \count($v) > 1)
                ->thenInvalid('You cannot set multiple provider types for the same provider')
            ->end()
            ->validate()
                ->ifTrue(static fn ($v) => !$v)
                ->thenInvalid('You must set a provider definition for the provider.')
            ->end()
        ;
    }

    private function addPasswordHashersSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('password_hashers', 'password_hasher')
                    ->example([
                        'App\Entity\User1' => 'auto',
                        'App\Entity\User2' => [
                            'algorithm' => 'auto',
                            'time_cost' => 8,
                            'cost' => 13,
                        ],
                    ])
                    ->requiresAtLeastOneElement()
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('class')
                    ->prototype('array')
                        ->canBeUnset()
                        ->performNoDeepMerging()
                        ->acceptAndWrap(['string'], 'algorithm')
                        ->children()
                            ->scalarNode('algorithm')
                                ->resolvesAtCompileTime()
                                ->cannotBeEmpty()
                                ->validate()
                                    ->ifTrue(static fn ($v) => !\is_string($v))
                                    ->thenInvalid('You must provide a string value.')
                                ->end()
                            ->end()
                            ->arrayNode('migrate_from')
                                ->resolvesAtCompileTime()
                                ->acceptAndWrap(['string'])
                                ->prototype('scalar')->end()
                            ->end()
                            ->scalarNode('hash_algorithm')->info('Name of hashing algorithm for PBKDF2 (i.e. sha256, sha512, etc..) See hash_algos() for a list of supported algorithms.')->defaultValue('sha512')->end()
                            ->scalarNode('key_length')->defaultValue(40)->end()
                            ->booleanNode('ignore_case')->defaultFalse()->end()
                            ->booleanNode('encode_as_base64')->defaultTrue()->end()
                            ->scalarNode('iterations')->defaultValue(5000)->end()
                            ->integerNode('cost')
                                ->info('Defaults to the lowest value bcrypt accepts when "framework.test" is enabled.')
                                ->min(4)
                                ->max(31)
                                ->defaultNull()
                            ->end()
                            ->scalarNode('memory_cost')->resolvesAtCompileTime()->info('Defaults to the lowest value argon2 accepts when "framework.test" is enabled.')->defaultNull()->end()
                            ->scalarNode('time_cost')->info('Defaults to the lowest value argon2 accepts when "framework.test" is enabled.')->defaultNull()->end()
                            ->scalarNode('id')->resolvesAtCompileTime()->end()
                        ->end()
                    ->end()
                ->end()
        ->end();
    }

    private function addResetPasswordSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('reset_password')
                    ->info('Tokens that let users who forgot their password choose a new one.')
                    ->canBeEnabled()
                    ->children()
                        ->appendFromCallback($this->appendResetPasswordManagerOptions(...))
                        ->arrayNode('named_managers', 'named_manager')
                            ->info('Additional token managers with their own options, for example one per user provider.')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('name')
                            ->validate()
                                ->ifTrue(static fn ($v) => isset($v['default']))
                                ->thenInvalid('"default" is a reserved name.')
                            ->end()
                            ->arrayPrototype()
                                ->children()
                                    ->appendFromCallback($this->appendResetPasswordManagerOptions(...))
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    private function appendResetPasswordManagerOptions(NodeBuilder $builder): void
    {
        $builder
            ->scalarNode('provider')
                ->resolvesAtCompileTime()
                ->info('The user provider to load users from, required when several are configured.')
            ->end()
            ->scalarNode('storage')
                ->resolvesAtCompileTime()
                ->info(\sprintf('A service id that implements "%s". Defaults to a table of the default Doctrine connection.', ResetPasswordRequestStorageInterface::class))
            ->end()
            ->integerNode('lifetime')
                ->min(1)
                ->defaultValue(3600)
                ->info('The number of seconds a token is valid for.')
            ->end()
            ->integerNode('throttle_limit')
                ->min(0)
                ->defaultValue(60)
                ->info('The number of seconds a user has to wait before asking for another token, unless the previous one has expired.')
            ->end()
            ->arrayNode('signature_properties', 'signature_property')
                ->prototype('scalar')->end()
                ->info('Properties of your User, besides the password, that invalidate the existing tokens when they change.')
                ->example(['email'])
            ->end()
            ->arrayNode('secret')
                ->info('Secret used to sign the tokens. List several to rotate it: the first one signs, all of them verify.')
                ->acceptAndWrap(['string'])
                ->requiresAtLeastOneElement()
                ->performNoDeepMerging()
                ->defaultValue(['%kernel.secret%'])
                ->scalarPrototype()->cannotBeEmpty()->end()
            ->end()
        ;
    }

    private function getAccessDecisionStrategies(): array
    {
        return [
            self::STRATEGY_AFFIRMATIVE,
            self::STRATEGY_CONSENSUS,
            self::STRATEGY_UNANIMOUS,
            self::STRATEGY_PRIORITY,
        ];
    }
}
