CHANGELOG
=========

8.3
---

 * Add argument `$normalizeBackedEnumAttributes` to `AccessDecisionManager` to pass string-backed enum attributes to voters as their value
 * [BC BREAK] Allow `Voter::voteOnAttribute()` to return `null` to abstain
 * Add the `#[AsVoter]` attribute, to turn a method or an invokable class into a voter
 * Add `ResetPasswordTokenManager` and `ResetPasswordRequestStorageInterface` to manage the tokens that let users who forgot their password choose a new one
 * Add `ResetPasswordNotification` to send the link to choose a new password by email or SMS

8.2
---

 * Accept any `ExpressionLanguage` in `ExpressionVoter`
 * Add the `IS_AUTHENTICATED_RECENTLY` and `IS_AUTHENTICATED_VERY_RECENTLY` attributes, decided by `AuthenticationTrustResolver::isAuthenticatedRecently()` and `isAuthenticatedVeryRecently()`, and the `is_recently_authenticated()` and `is_very_recently_authenticated()` expression functions
 * Deprecate not implementing `isAuthenticatedRecently()` and `isAuthenticatedVeryRecently()` in a custom authentication trust resolver
 * Add `Vote::requestReAuthentication()` and `Vote::$reAuthenticationAttribute`, for a voter to tell that a fresh authentication could grant the attribute it denies
 * Make `ExpressionVoter` and `ClosureVoter` request a re-authentication when a check the expression or the closure made requested one
 * Make `AuthenticatedVoter` request a re-authentication when it denies `IS_AUTHENTICATED_FULLY` to a remember-me user
 * Add `TokenInterface::getAuthenticationProofs()` and `setAuthenticationProofs()`, implemented by `AbstractToken`, mapping the authentication methods the user proved to the time of the last proof of each
 * Deprecate not implementing `getAuthenticationProofs()` and `setAuthenticationProofs()` in a custom token
 * Add `AuthenticationMethod`, the RFC 8176 names of the authentication methods a token can hold a proof of
 * Deprecate passing more than one Security attribute to `AccessDecisionManager::decide()`, the `$allowMultipleAttributes` argument will be removed in 9.0
 * Allow a list of identifiers in the `$aud` argument of `OAuth2User`, as RFC 7662 §2.2 defines it
 * Allow using wildcards as placeholders in the keys of the `RoleHierarchy` map
 * Add argument `$parameters` to `SignatureHasher::computeSignatureHash()`, `acceptSignatureHash()` and `verifySignatureHash()`
 * Add `OidcUser::fromClaims()` and `OidcUserProvider` to build the users of the `oidc_login` authenticator from the claims returned by an OIDC provider
 * Add `GuestAuthorizationCheckerInterface` and allow passing a null user to `AuthorizationChecker::isGrantedForUser()` to check guest permissions
 * Add a `current_user()` function to `ExpressionLanguageProvider` and optional authorization checker, token storage and request stack arguments to its constructor
 * Accept a list of secrets in `SignatureHasher::__construct()` to rotate them
 * Add argument `$clock` to `SignatureHasher::__construct()`

8.1
---

 * Add support for enums in `SignatureHasher::computeSignatureHash()`
 * Add `getParentRoleNames()` method to `RoleHierarchyInterface`

8.0
---

 * Add argument `$accessDecision` to `AccessDecisionStrategyInterface::decide()`
 * Remove `PersistentTokenInterface::getClass()`
 * Remove the user FQCN from the remember-me cookie
 * Remove `RememberMeToken::getSecret()`
 * Remove `UserInterface::eraseCredentials()` and `TokenInterface::eraseCredentials()`,
   erase credentials e.g. using `__serialize()` instead
 * Add argument `$accessDecision` to `AccessDecisionManagerInterface::decide()` and `AuthorizationCheckerInterface::isGranted()`
 * Add argument `$vote` to `VoterInterface::vote()` and `Voter::voteOnAttribute()`
 * Add argument `$token` to `UserCheckerInterface::checkPostAuth()`
 * Make `UserChainProvider` implement `AttributesBasedUserProviderInterface`

7.4
---

 * Add `MermaidDumper` to dump Role Hierarchy graphs in the Mermaid.js flowchart format
 * Deprecate `PersistentTokenInterface::getClass()`, the user class will be removed from the remember-me cookie in 8.0
 * Add `extraData` property to `Vote` objects
 * Add argument `$accessDecision` to `AccessDecisionStrategyInterface`

7.3
---

 * Add `UserAuthorizationCheckerInterface` to test user authorization without relying on the session
 * Add `OfflineTokenInterface` to mark tokens that do not represent the currently logged-in user
 * Deprecate `UserInterface::eraseCredentials()` and `TokenInterface::eraseCredentials()`,
   erase credentials e.g. using `__serialize()` instead
 * Add ability for voters to explain their vote
 * Add support for voting on closures
 * Add `OAuth2User` with OAuth2 Access Token Introspection support for `OAuth2TokenHandler`

7.2
---

 * Make `AccessDecisionStrategyTestCase` compatible with PHPUnit 10+
 * Add `$token` argument to `UserCheckerInterface::checkPostAuth()`
 * Deprecate argument `$secret` of `RememberMeToken`
 * Deprecate returning an empty string in `UserInterface::getUserIdentifier()`

7.0
---

 * Remove the `Security` class, use `Symfony\Bundle\SecurityBundle\Security` instead
 * Require explicit argument when calling `TokenStorage::setToken()`
 * Change argument `$lastUsed` of `TokenProviderInterface::updateToken()` to accept `DateTimeInterface`

6.4
---

 * Make `PersistentToken` immutable
 * Deprecate accepting only `DateTime` for `TokenProviderInterface::updateToken()`, use `DateTimeInterface` instead

6.3
---

 * Add `AttributesBasedUserProviderInterface` to allow `$attributes` optional argument on `loadUserByIdentifier`
 * Add `OidcUser` with OIDC support for `OidcUserInfoTokenHandler`

6.2
---

 * Deprecate the `Security` class, use `Symfony\Bundle\SecurityBundle\Security` instead
 * Change the signature of `TokenStorageInterface::setToken()` to `setToken(?TokenInterface $token)`
 * Deprecate calling `TokenStorage::setToken()` without arguments
 * Add a `ChainUserChecker` to allow calling multiple user checkers for a firewall

6.0
---

 * `TokenInterface` does not extend `Serializable` anymore
 * Remove all classes in the `Core\Encoder\`  sub-namespace, use the `PasswordHasher` component instead
 * Remove methods `getPassword()` and `getSalt()` from `UserInterface`, use `PasswordAuthenticatedUserInterface`
   or `LegacyPasswordAuthenticatedUserInterface` instead
* `AccessDecisionManager` requires the strategy to be passed as in instance of `AccessDecisionStrategyInterface`

5.4.21
------

 * [BC BREAK] `AccessDecisionStrategyTestCase::provideStrategyTests()` is now static

5.4
---

 * Add a `CacheableVoterInterface` for voters that vote only on identified attributes and subjects
 * Deprecate `AuthenticationEvents::AUTHENTICATION_FAILURE`, use the `LoginFailureEvent` instead
 * Deprecate `AnonymousToken`, as the related authenticator was deprecated in 5.3
 * Deprecate `Token::getCredentials()`, tokens should no longer contain credentials (as they represent authenticated sessions)
 * Deprecate returning `string|\Stringable` from `Token::getUser()` (it must return a `UserInterface`)
 * Deprecate `AuthenticatedVoter::IS_AUTHENTICATED_ANONYMOUSLY` and `AuthenticatedVoter::IS_ANONYMOUS`,
   use `AuthenticatedVoter::IS_AUTHENTICATED_FULLY` or `AuthenticatedVoter::IS_AUTHENTICATED` instead.
 * Deprecate `AuthenticationTrustResolverInterface::isAnonymous()` and the `is_anonymous()` expression
   function as anonymous no longer exists in version 6, use the `isFullFledged()` or the new
   `isAuthenticated()` instead if you want to check if the request is (fully) authenticated.
 * Deprecate the `$authenticationManager` argument of the `AuthorizationChecker` constructor
 * Deprecate setting the `$alwaysAuthenticate` argument to `true` and not setting the
   `$exceptionOnNoToken` argument to `false` of `AuthorizationChecker`
 * Deprecate methods `TokenInterface::isAuthenticated()` and `setAuthenticated`,
   return null from "getUser()" instead when a token is not authenticated
 * Add `AccessDecisionStrategyInterface` to allow custom access decision strategies
 * Add access decision strategies `AffirmativeStrategy`, `ConsensusStrategy`, `PriorityStrategy`, `UnanimousStrategy`
 * Deprecate passing the strategy as string to `AccessDecisionManager`,
   pass an instance of `AccessDecisionStrategyInterface` instead
 * Flag `AccessDecisionManager` as `@final`

5.3
---

The CHANGELOG for version 5.3 and earlier can be found at https://github.com/symfony/symfony/blob/5.3/src/Symfony/Component/Security/CHANGELOG.md
