<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\DataCollector;

use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingExceptionInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\TraceableAccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\TraceableVoter;
use Symfony\Component\Security\Core\Dumper\MermaidDumper;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\FirewallMapInterface;
use Symfony\Component\Security\Http\Impersonate\ImpersonateUrlGenerator;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;
use Symfony\Component\VarDumper\Caster\ClassStub;
use Symfony\Component\VarDumper\Cloner\Data;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @final
 */
class SecurityDataCollector extends DataCollector implements LateDataCollectorInterface
{
    private bool $hasVarDumper;
    private ?array $deauthentication = null;

    public function __construct(
        private ?TokenStorageInterface $tokenStorage = null,
        private ?RoleHierarchyInterface $roleHierarchy = null,
        private ?LogoutUrlGenerator $logoutUrlGenerator = null,
        private ?AccessDecisionManagerInterface $accessDecisionManager = null,
        private ?FirewallMapInterface $firewallMap = null,
        private ?TraceableFirewallListener $firewall = null,
        private ?ImpersonateUrlGenerator $impersonateUrlGenerator = null,
        private MermaidDumper $mermaidDumper = new MermaidDumper(),
        private ?UrlMatcherInterface $urlMatcher = null,
        private array $csrfFieldAttr = [],
    ) {
        $this->hasVarDumper = class_exists(ClassStub::class);
    }

    public function collectDeauthentication(TokenDeauthenticatedEvent $event): void
    {
        $this->deauthentication = [
            'reason' => $event->getReason(),
            'providers' => $event->getProviderClasses(),
            'user' => $event->getOriginalToken()->getUserIdentifier(),
        ];
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $firewallConfig = $this->firewallMap instanceof FirewallMap ? $this->firewallMap->getFirewallConfig($request) : null;

        // triggering a lazy firewall can use the session, which a stateless request forbids
        $lazyFirewallPending = $request->attributes->getBoolean('_stateless')
            && !$request->attributes->has('_security_firewall_run')
            && null !== $firewallConfig
            && $firewallConfig->isSecurityEnabled()
            && !$firewallConfig->isStateless();

        if (null === $this->tokenStorage) {
            $this->data = [
                'enabled' => false,
                'authenticated' => false,
                'impersonated' => false,
                'impersonator_user' => null,
                'impersonation_exit_path' => null,
                'impersonation_exit_form' => null,
                'token' => null,
                'token_class' => null,
                'logout_url' => null,
                'logout_form' => null,
                'user' => '',
                'roles' => [],
                'inherited_roles' => [],
                'supports_role_hierarchy' => null !== $this->roleHierarchy,
            ];
        } elseif ($lazyFirewallPending || null === $token = $this->tokenStorage->getToken()) {
            $this->data = [
                'enabled' => true,
                'authenticated' => false,
                'impersonated' => false,
                'impersonator_user' => null,
                'impersonation_exit_path' => null,
                'impersonation_exit_form' => null,
                'token' => null,
                'token_class' => null,
                'logout_url' => null,
                'logout_form' => null,
                'user' => '',
                'roles' => [],
                'inherited_roles' => [],
                'supports_role_hierarchy' => null !== $this->roleHierarchy,
            ];
        } else {
            $inheritedRoles = [];
            $assignedRoles = $token->getRoleNames();

            $impersonatorUser = null;
            if ($token instanceof SwitchUserToken) {
                $originalToken = $token->getOriginalToken();
                $impersonatorUser = $originalToken->getUserIdentifier();
            }

            if ($this->roleHierarchy) {
                foreach ($this->roleHierarchy->getReachableRoleNames($assignedRoles) as $role) {
                    if (!\in_array($role, $assignedRoles, true)) {
                        $inheritedRoles[] = $role;
                    }
                }
            }

            $logoutUrl = null;
            $logoutForm = null;
            if ($this->logoutUrlGenerator && method_exists($token, 'getFirewallName')) {
                try {
                    $logoutUrl = $this->logoutUrlGenerator->getLogoutPath($token->getFirewallName());
                    $logoutForm = $this->getFormIfOnlyPostIsAllowed($logoutUrl, $this->logoutUrlGenerator->getLogoutForm($token->getFirewallName()));
                } catch (\Exception) {
                    // fail silently when the logout URL cannot be generated
                }
            }

            $this->data = [
                'enabled' => true,
                'authenticated' => (bool) $token->getUser(),
                'impersonated' => null !== $impersonatorUser,
                'impersonator_user' => $impersonatorUser,
                'impersonation_exit_path' => null,
                'impersonation_exit_form' => null,
                'token' => $token,
                'token_class' => $token::class,
                'logout_url' => $logoutUrl,
                'logout_form' => $logoutForm,
                'user' => $token->getUserIdentifier(),
                'roles' => $assignedRoles,
                'inherited_roles' => array_unique($inheritedRoles),
                'supports_role_hierarchy' => null !== $this->roleHierarchy,
            ];
        }

        // collect voters and access decision manager information
        if ($this->accessDecisionManager instanceof TraceableAccessDecisionManager) {
            $this->data['voter_strategy'] = $this->accessDecisionManager->getStrategy();
            $this->data['voters'] = $this->accessDecisionManager->getVoters();
            $this->data['access_decision_log'] = $this->accessDecisionManager->getDecisionLog();
        } else {
            $this->data['access_decision_log'] = [];
            $this->data['voter_strategy'] = 'unknown';
            $this->data['voters'] = [];
        }

        // collect firewall context information
        $this->data['firewall'] = null;
        if (null !== $firewallConfig) {
            $this->data['firewall'] = [
                'name' => $firewallConfig->getName(),
                'request_matcher' => $firewallConfig->getRequestMatcher(),
                'security_enabled' => $firewallConfig->isSecurityEnabled(),
                'stateless' => $firewallConfig->isStateless(),
                'provider' => $firewallConfig->getProvider(),
                'context' => $firewallConfig->getContext(),
                'entry_point' => $firewallConfig->getEntryPoint(),
                'access_denied_handler' => $firewallConfig->getAccessDeniedHandler(),
                'access_denied_url' => $firewallConfig->getAccessDeniedUrl(),
                'user_checker' => $firewallConfig->getUserChecker(),
                'authenticators' => $firewallConfig->getAuthenticators(),
            ];

            if ($this->data['impersonated'] && null !== $firewallConfig->getSwitchUser()) {
                try {
                    $this->data['impersonation_exit_path'] = $this->impersonateUrlGenerator?->generateExitPath();
                    $this->data['impersonation_exit_form'] = $this->impersonateUrlGenerator ? $this->getFormIfOnlyPostIsAllowed($this->data['impersonation_exit_path'], $this->impersonateUrlGenerator->generateExitForm()) : null;
                } catch (\Exception) {
                    // fail silently when the exit impersonation path cannot be generated
                }
            }
        }

        // collect firewall listeners information
        $this->data['listeners'] = [];
        if ($this->firewall) {
            $this->data['listeners'] = $this->firewall->getWrappedListeners();
        }

        $this->data['authenticators'] = $this->firewall ? $this->firewall->getAuthenticatorsInfo() : [];

        // kept until reset(), which runs before the next main request: sub-requests of the
        // same request must report it too, the main profile is not always collected first
        $this->data['deauthentication'] = $this->deauthentication;

        if ($this->data['listeners'] && !($this->data['firewall']['stateless'] ?? true) && !$lazyFirewallPending) {
            $authCookieName = "{$this->data['firewall']['name']}_auth_profile_token";
            $deauthCookieName = "{$this->data['firewall']['name']}_deauth_profile_token";
            $profileToken = $response->headers->get('X-Debug-Token');

            $this->data['auth_profile_token'] = $request->cookies->get($authCookieName);
            $this->data['deauth_profile_token'] = $request->cookies->get($deauthCookieName);

            if ($this->data['authenticated'] && !$this->data['auth_profile_token']) {
                $response->headers->setCookie(new Cookie($authCookieName, $profileToken));

                $this->data['deauth_profile_token'] = null;
                $response->headers->clearCookie($deauthCookieName);
            } elseif (!$this->data['authenticated'] && !$this->data['deauth_profile_token']) {
                $response->headers->setCookie(new Cookie($deauthCookieName, $profileToken));

                $this->data['auth_profile_token'] = null;
                $response->headers->clearCookie($authCookieName);
            }
        }
    }

    public function reset(): void
    {
        $this->data = [];
        $this->deauthentication = null;
    }

    public function lateCollect(): void
    {
        if ($this->data instanceof Data) {
            return;
        }

        if ($this->hasVarDumper && isset($this->data['token_class'])) {
            $this->data['token_class'] = new ClassStub($this->data['token_class']);
        }

        $voters = [];
        foreach ($this->data['voters'] ?? [] as $voter) {
            if ($voter instanceof TraceableVoter) {
                $voter = $voter->getDecoratedVoter();
            }

            $voterName = $voter instanceof \Stringable ? (string) $voter : $voter::class;
            $voters[] = $this->hasVarDumper ? new ClassStub($voterName) : $voterName;
        }
        $this->data['voters'] = $voters;

        foreach ($this->data['access_decision_log'] ?? [] as $key => $log) {
            $this->data['access_decision_log'][$key]['voter_details'] = [];
            foreach ($log['voterDetails'] as $voterDetail) {
                $voterClass = $voterDetail['voter'] instanceof \Stringable ? (string) $voterDetail['voter'] : $voterDetail['voter']::class;
                $classData = $this->hasVarDumper ? new ClassStub($voterClass) : $voterClass;
                $this->data['access_decision_log'][$key]['voter_details'][] = [
                    'class' => $classData,
                    'attributes' => $voterDetail['attributes'], // Only displayed for unanimous strategy
                    'vote' => $voterDetail['vote'],
                    'reasons' => $voterDetail['reasons'] ?? [],
                ];
            }
            unset($this->data['access_decision_log'][$key]['voterDetails']);
        }

        if ($this->roleHierarchy) {
            $this->data['roles_diagram'] = $this->mermaidDumper->dump($this->roleHierarchy);
        }

        $this->data = $this->cloneVar($this->data);
    }

    /**
     * Checks if security is enabled.
     */
    public function isEnabled(): bool
    {
        return $this->data['enabled'];
    }

    /**
     * Gets the user.
     */
    public function getUser(): string
    {
        return $this->data['user'];
    }

    /**
     * Gets the roles of the user.
     */
    public function getRoles(): array|Data
    {
        return $this->data['roles'];
    }

    /**
     * Gets the inherited roles of the user.
     */
    public function getInheritedRoles(): array|Data
    {
        return $this->data['inherited_roles'];
    }

    /**
     * Checks if the data contains information about inherited roles. Still the inherited
     * roles can be an empty array.
     */
    public function supportsRoleHierarchy(): bool
    {
        return $this->data['supports_role_hierarchy'];
    }

    /**
     * Checks if the user is authenticated or not.
     */
    public function isAuthenticated(): bool
    {
        return $this->data['authenticated'];
    }

    public function isImpersonated(): bool
    {
        return $this->data['impersonated'];
    }

    public function getImpersonatorUser(): ?string
    {
        return $this->data['impersonator_user'];
    }

    public function getImpersonationExitPath(): ?string
    {
        return $this->data['impersonation_exit_path'];
    }

    /**
     * Returns the form exiting the impersonation when its path accepts POST but not GET requests.
     *
     * @return array{action: string, fields: array<string, string>, csrf_field: string|null, csrf_field_attr: array<string, mixed>}|null
     */
    public function getImpersonationExitForm(): ?array
    {
        return $this->getForm('impersonation_exit_form');
    }

    /**
     * Get the class name of the security token.
     */
    public function getTokenClass(): string|Data|null
    {
        return $this->data['token_class'];
    }

    /**
     * Get the full security token class as Data object.
     */
    public function getToken(): ?Data
    {
        return $this->data['token'];
    }

    /**
     * Get the logout URL.
     */
    public function getLogoutUrl(): ?string
    {
        return $this->data['logout_url'];
    }

    /**
     * Returns the logout form when the logout path accepts POST but not GET requests.
     *
     * @return array{action: string, fields: array<string, string>, csrf_field: string|null, csrf_field_attr: array<string, mixed>}|null
     */
    public function getLogoutForm(): ?array
    {
        return $this->getForm('logout_form');
    }

    /**
     * Returns the FQCN of the security voters enabled in the application.
     *
     * @return string[]|Data
     */
    public function getVoters(): array|Data
    {
        return $this->data['voters'];
    }

    /**
     * Returns the strategy configured for the security voters.
     */
    public function getVoterStrategy(): string
    {
        return $this->data['voter_strategy'];
    }

    /**
     * Returns the log of the security decisions made by the access decision manager.
     */
    public function getAccessDecisionLog(): array|Data
    {
        return $this->data['access_decision_log'];
    }

    /**
     * Returns the configuration of the current firewall context.
     */
    public function getFirewall(): array|Data|null
    {
        return $this->data['firewall'];
    }

    public function getListeners(): array|Data
    {
        return $this->data['listeners'];
    }

    public function getAuthenticators(): array|Data
    {
        return $this->data['authenticators'];
    }

    public function getAuthProfileToken(): string|Data|null
    {
        return $this->data['auth_profile_token'] ?? null;
    }

    public function getDeauthProfileToken(): string|Data|null
    {
        return $this->data['deauth_profile_token'] ?? null;
    }

    /**
     * Returns information about why the user was deauthenticated, if applicable.
     *
     * @return array{reason: ?string, providers: list<class-string>, user: string}|Data|null
     */
    public function getDeauthentication(): array|Data|null
    {
        return $this->data['deauthentication'] ?? null;
    }

    public function getName(): string
    {
        return 'security';
    }

    public function getRolesDiagram(): ?string
    {
        return $this->data['roles_diagram'] ?? null;
    }

    private function getForm(string $key): ?array
    {
        $form = $this->data[$key] ?? null;

        // the profile stores the form as a Data object, unwrap it so that the template gets scalar attribute values
        if ($form instanceof Data) {
            $form = $form->getValue(true);
        }

        return \is_array($form) ? $form : null;
    }

    /**
     * Keeps the form only when the router rejects a GET request to the link and accepts a POST request to the form action, so that the toolbar keeps using the link everywhere else.
     *
     * @param array{action: string, fields: array<string, string>, csrf_field: string|null} $form
     *
     * @return array{action: string, fields: array<string, string>, csrf_field: string|null, csrf_field_attr: array<string, mixed>}|null
     */
    private function getFormIfOnlyPostIsAllowed(?string $url, array $form): ?array
    {
        if (null === $this->urlMatcher || null === $url || '' === $form['action'] || $this->matches($url, 'GET') || !$this->matches($form['action'], 'POST')) {
            return null;
        }

        return $form + ['csrf_field_attr' => null !== $form['csrf_field'] ? $this->csrfFieldAttr : []];
    }

    private function matches(string $url, string $method): bool
    {
        $originalContext = $this->urlMatcher->getContext();
        $context = (clone $originalContext)->setMethod($method);

        // the generator returns an absolute or network path when the route requires another host or scheme
        if (null !== $host = parse_url($url, \PHP_URL_HOST)) {
            $scheme = parse_url($url, \PHP_URL_SCHEME) ?? $context->getScheme();
            $context->setScheme($scheme)->setHost($host);
        }

        $pathInfo = parse_url($url, \PHP_URL_PATH) ?: '/';

        if ('' !== $baseUrl = $context->getBaseUrl()) {
            if ($pathInfo !== $baseUrl && !str_starts_with($pathInfo, $baseUrl.'/')) {
                return false;
            }

            $pathInfo = substr($pathInfo, \strlen($baseUrl)) ?: '/';
        }

        $context->setPathInfo($pathInfo)->setQueryString(parse_url($url, \PHP_URL_QUERY) ?? '');
        $this->urlMatcher->setContext($context);

        try {
            $this->urlMatcher->match($pathInfo);

            return true;
        } catch (RoutingExceptionInterface) {
            return false;
        } finally {
            $this->urlMatcher->setContext($originalContext);
        }
    }
}
