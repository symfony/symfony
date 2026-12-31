<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Authenticator;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\OidcUserProvider;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\UnsupportedReasons;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcIdToken;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcSignatureVerifier;
use Symfony\Component\Security\Http\Authenticator\OidcLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\OidcAuthorizationRequestEvent;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\OAuth2\Dpop\DpopProofFactory;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[AllowMockObjectsWithoutExpectations]
class OidcLoginAuthenticatorTest extends TestCase
{
    private const DPOP_JWK = [
        'kty' => 'EC',
        'crv' => 'P-256',
        'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
        'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
        'd' => 'iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220',
    ];

    private OidcClientInterface $oidcClient;
    private OidcDiscovery $discovery;
    private AuthenticationSuccessHandlerInterface $successHandler;
    private AuthenticationFailureHandlerInterface $failureHandler;

    protected function setUp(): void
    {
        $this->discovery = $this->createDiscovery([
            'authorization_endpoint' => 'https://provider.example.com/authorize',
            'token_endpoint' => 'https://provider.example.com/token',
            'issuer' => 'https://provider.example.com',
            'userinfo_endpoint' => 'https://provider.example.com/userinfo',
            'jwks_uri' => 'https://provider.example.com/jwks',
        ]);

        $this->oidcClient = $this->createMock(OidcClientInterface::class);

        $this->successHandler = $this->createStub(AuthenticationSuccessHandlerInterface::class);
        $this->failureHandler = $this->createStub(AuthenticationFailureHandlerInterface::class);
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createDiscovery(array $configuration): OidcDiscovery
    {
        return new OidcDiscovery(
            new MockHttpClient(static fn (): MockResponse => new JsonMockResponse($configuration)),
            new ArrayAdapter(),
            'https://provider.example.com/.well-known/openid-configuration',
        );
    }

    public function testSupportsCallbackWithCode()
    {
        $authenticator = $this->createAuthenticator();

        $this->assertTrue($authenticator->supports(Request::create('/oidc/callback?code=abc&state=xyz')));
    }

    public function testSupportsCallbackWithError()
    {
        $authenticator = $this->createAuthenticator();

        $this->assertTrue($authenticator->supports(Request::create('/oidc/callback?error=access_denied')));
    }

    public function testDoesNotSupportWrongPath()
    {
        $authenticator = $this->createAuthenticator();

        $this->assertFalse($authenticator->supports(Request::create('/other-path?code=abc')));
    }

    public function testUnsupportedReasons()
    {
        $authenticator = $this->createAuthenticator();

        $request = Request::create('/other-path?code=abc');
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());

        $this->assertFalse($authenticator->supports($request));
        $this->assertSame(['the request path "/other-path" does not match the "check_path" option "/oidc/callback"'], $reasons->all());

        $request = Request::create('/oidc/callback?code=abc');
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());

        $this->assertTrue($authenticator->supports($request));
        $this->assertSame([], $reasons->all());
    }

    public function testSupportsTheCallbackPathWithoutAnyParameter()
    {
        // the route declared for the callback path carries no controller, so a request
        // getting past the authenticator would be reported as a routing error
        $authenticator = $this->createAuthenticator();

        $this->assertTrue($authenticator->supports(Request::create('/oidc/callback')));
    }

    public function testAuthenticateRejectsACallbackWithoutAnyParameter()
    {
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRequiresASession()
    {
        $authenticator = $this->createAuthenticator();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('stores the OIDC "state", "nonce" and PKCE code verifier in the session');

        $authenticator->authenticate(Request::create('/oidc/callback?code=abc&state=xyz'));
    }

    public function testStartRequiresASession()
    {
        $authenticator = $this->createAuthenticator();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('nor on a stateless firewall');

        $authenticator->start(Request::create('/protected'));
    }

    public function testAuthenticate()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->willReturn([
                'access_token' => 'access-123',
                'id_token' => $idToken,
            ]);

        $this->oidcClient->expects($this->once())
            ->method('fetchUserInfo')
            ->with('access-123')
            ->willReturn([
                'sub' => 'user-42',
                'email' => 'test@example.com',
                'name' => 'Test User',
            ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $passport = $authenticator->authenticate($request);

        $this->assertInstanceOf(SelfValidatingPassport::class, $passport);
        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
        // no remember-me: it would re-establish a session without contacting the IdP,
        // and the OIDC user provider cannot reload a user by its identifier alone
        $this->assertFalse($passport->hasBadge(RememberMeBadge::class));
        $this->assertSame('access-123', $passport->getAttribute('oidc_token_data')['access_token']);
    }

    public function testAuthenticateVerifiesTheIdTokenSignature()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildSignedIdToken(['nonce' => $nonce]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(signatureVerifier: $this->createSignatureVerifier());
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    #[DataProvider('getUnverifiableIdTokens')]
    public function testAuthenticateRejectsAnIdTokenTheProviderDidNotSign(string $idTokenBuilder, string $expectedMessage)
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            // the attacker owns the claims: the identity and the roles they carry
            'id_token' => $this->$idTokenBuilder(['nonce' => $nonce, 'sub' => 'admin', 'roles' => ['ROLE_ADMIN']]),
        ]);
        $this->oidcClient->expects($this->never())->method('fetchUserInfo');

        $authenticator = $this->createAuthenticator(signatureVerifier: $this->createSignatureVerifier());

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $authenticator->authenticate($this->createCallbackRequest($state, $nonce));
    }

    public static function getUnverifiableIdTokens(): iterable
    {
        yield 'forged signature' => ['buildForgedIdToken', 'The ID token signature is invalid.'];
        yield 'no signature at all' => ['buildUnsecuredIdToken', 'The ID token is not signed with any of the expected algorithms ("ES256").'];
        yield 'signature of another provider' => ['buildIdToken', 'The ID token is not signed with any of the expected algorithms ("ES256").'];
    }

    #[DataProvider('getUnverifiableIdTokens')]
    public function testAuthenticateAcceptsAnyIdTokenWhenTheSignatureIsNotVerified(string $idTokenBuilder, string $expectedMessage)
    {
        // without a verifier, the transport security of the token endpoint request is the
        // only thing standing between the provider and a forged token: this is the very
        // behavior the "id_token_signature.required" option opts out of
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->$idTokenBuilder(['nonce' => $nonce, 'sub' => 'admin', 'roles' => ['ROLE_ADMIN']]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'admin']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $this->assertSame('admin', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    public function testAuthenticateDoesNotGrantRolesFromClaims()
    {
        // a "roles" claim returned by the provider must not be mass-assigned onto the
        // OidcUser roles: the login flow always yields the default ROLE_USER
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'user-42',
            'roles' => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $passport = $authenticator->authenticate($request);

        $this->assertSame(['ROLE_USER'], $passport->getUser()->getRoles());
    }

    public function testAuthenticateIgnoresProviderSuppliedIdentifierClaim()
    {
        // a provider "userIdentifier" claim must not override the identity derived
        // from the configured identifier claim
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'user-42',
            'userIdentifier' => 'spoofed-identity',
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $passport = $authenticator->authenticate($request);

        $this->assertSame('user-42', $passport->getUser()->getUserIdentifier());
        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    public function testAuthenticateWithIdTokenDataSource()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken([
            'nonce' => $nonce,
            'sub' => 'user-42',
            'email' => 'test@example.com',
        ]);

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->willReturn([
                'access_token' => 'access-123',
                'id_token' => $idToken,
            ]);

        $this->oidcClient->expects($this->never())
            ->method('fetchUserInfo');

        $authenticator = $this->createAuthenticator(['user_data_source' => 'id_token']);
        $request = $this->createCallbackRequest($state, $nonce);

        $passport = $authenticator->authenticate($request);

        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    public function testAuthenticateWithCustomUserIdentifierClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'user-42',
            'email' => 'test@example.com',
        ]);

        $authenticator = $this->createAuthenticator(['user_identifier_claim' => 'email']);
        $request = $this->createCallbackRequest($state, $nonce);

        $passport = $authenticator->authenticate($request);

        $this->assertSame('test@example.com', $passport->getBadge(UserBadge::class)->getUserIdentifier());
        // the user provider receives that identifier, and the built-in one keeps it
        $this->assertSame('test@example.com', $passport->getUser()->getUserIdentifier());
    }

    public function testAuthenticateRejectsANonStringUserIdentifierClaim()
    {
        // providers do send numeric values in custom claims; a non-string identifier
        // must fail authentication cleanly instead of escaping as a TypeError
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'user-42',
            'uid' => 12345,
        ]);

        $authenticator = $this->createAuthenticator(['user_identifier_claim' => 'uid']);
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The "uid" claim is missing or invalid in the OIDC response.');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRejectsUserInfoSubMismatchWithACustomUserIdentifierClaim()
    {
        // the "sub" binding of OIDC Core 1.0, Section 5.3.2 is what ties the UserInfo
        // document to the authenticated user: it holds whatever claim the identifier
        // is read from, so a swapped document cannot define the identity
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'other-user',
            'email' => 'victim@example.com',
        ]);

        $authenticator = $this->createAuthenticator(['user_identifier_claim' => 'email']);
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The "sub" claim from the UserInfo endpoint does not match the ID token.');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateLoadsTheUserFromTheFirewallUserProvider()
    {
        // the firewall's user provider is what loads the user, and mapping claims onto
        // roles is what it is for: it receives the verified identifier and every claim,
        // including the ones the built-in OIDC provider refuses to map by itself
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'user-42',
            'email' => 'test@example.com',
            'roles' => ['admin'],
        ]);

        $userProvider = new class implements AttributesBasedUserProviderInterface {
            public array $claims = [];

            public function loadUserByIdentifier(string $identifier, array $attributes = []): UserInterface
            {
                $this->claims = $attributes;

                return new InMemoryUser($identifier, null, array_map(static fn (string $role): string => 'ROLE_'.strtoupper($role), $attributes['roles'] ?? []));
            }

            public function refreshUser(UserInterface $user): UserInterface
            {
                throw new UnsupportedUserException();
            }

            public function supportsClass(string $class): bool
            {
                return InMemoryUser::class === $class;
            }
        };

        $authenticator = $this->createAuthenticator(userProvider: $userProvider);
        $request = $this->createCallbackRequest($state, $nonce);

        $user = $authenticator->authenticate($request)->getUser();

        $this->assertInstanceOf(InMemoryUser::class, $user);
        $this->assertSame('user-42', $user->getUserIdentifier());
        $this->assertSame(['ROLE_ADMIN'], $user->getRoles());
        $this->assertSame('test@example.com', $userProvider->claims['email']);
    }

    public function testAuthenticateReadsAResponsePostedByTheProvider()
    {
        // OAuth 2.0 Form Post Response Mode: the provider answers with a page that submits
        // the authorization response to the "check_path", so the parameters arrive in the
        // body of a POST instead of the query string
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->willReturn(['access_token' => 'access-123', 'id_token' => $this->buildIdToken(['nonce' => $nonce])]);
        $this->oidcClient->expects($this->once())
            ->method('fetchUserInfo')
            ->willReturn(['sub' => 'user-42']);

        $passport = $this->createAuthenticator()->authenticate($this->createPostedCallbackRequest($state, $nonce, ['iss' => 'https://provider.example.com']));

        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    public function testAuthenticateReadsNothingFromTheQueryStringOfAPostedResponse()
    {
        // the response is the one the provider posted: a query string added to the action
        // of the form is not another half of it
        $state = bin2hex(random_bytes(16));

        $request = $this->createPostedCallbackRequest($state, bin2hex(random_bytes(16)));
        $request->query->set('state', $state);
        $request->query->set('iss', 'https://attacker.example.com');
        $request->request->remove('state');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state');

        $this->createAuthenticator()->authenticate($request);
    }

    public function testAuthenticateReportsAnErrorPostedByTheProvider()
    {
        // an error response travels in the response mode that was asked for too
        // (OIDC Core 1.0, Section 3.1.2.6)
        $state = bin2hex(random_bytes(16));

        $request = $this->createPostedCallbackRequest($state, bin2hex(random_bytes(16)));
        $request->request->remove('code');
        $request->request->set('error', 'access_denied');
        $request->request->set('error_description', 'User denied access');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('OIDC provider returned an error: "User denied access"');

        $this->createAuthenticator()->authenticate($request);
    }

    public function testAuthenticateWithInvalidState()
    {
        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest('valid-state', 'nonce');
        $request->query->set('state', 'wrong-state');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRejectsEmptyStateWhenNoneStored()
    {
        // login CSRF: an attacker-crafted callback with an empty "state" must not pass
        // when the victim's session holds no state (empty === empty would otherwise match)
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?code=attacker-code&state=');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateAcceptsTheIssParameterOfTheExpectedIssuer()
    {
        // RFC 9207: the "iss" authorization response parameter names the provider that
        // issued the response, and must be the expected one
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->willReturn(['access_token' => 'access-123', 'id_token' => $this->buildIdToken(['nonce' => $nonce])]);
        $this->oidcClient->expects($this->once())
            ->method('fetchUserInfo')
            ->willReturn(['sub' => 'user-42']);

        $passport = $this->createAuthenticator()->authenticate($this->createCallbackRequest($state, $nonce, query: ['iss' => 'https://provider.example.com']));

        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    public function testAuthenticateRejectsTheIssParameterOfAnotherIssuer()
    {
        // the response of another provider is rejected before any request is sent
        // to the token endpoint (mix-up attack), and the attempt is consumed anyway
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->expects($this->never())->method('exchangeCode');

        $request = $this->createCallbackRequest($state, $nonce, query: ['iss' => 'https://evil.example.com']);

        try {
            $this->createAuthenticator()->authenticate($request);
            $this->fail('An AuthenticationException should have been thrown.');
        } catch (AuthenticationException $e) {
            $this->assertSame('The OIDC callback "iss" parameter does not match the expected issuer.', $e->getMessage());
        }

        $this->assertFalse($request->getSession()->has('_security.oidc_login.main.attempt.'.$state));
    }

    public function testAuthenticateRequiresTheIssParameterWhenTheProviderSupportsIt()
    {
        // a provider announcing support sends the parameter on every response, so a
        // callback without it did not come from it
        $this->discovery = $this->createDiscovery([
            'issuer' => 'https://provider.example.com',
            'authorization_endpoint' => 'https://provider.example.com/authorize',
            'token_endpoint' => 'https://provider.example.com/token',
            'userinfo_endpoint' => 'https://provider.example.com/userinfo',
            'jwks_uri' => 'https://provider.example.com/jwks',
            'authorization_response_iss_parameter_supported' => true,
        ]);
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The OIDC provider announces support for the "iss" authorization response parameter, but the callback does not carry it.');

        $this->createAuthenticator()->authenticate($this->createCallbackRequest($state, $nonce));
    }

    public function testAuthenticateWithProviderError()
    {
        // the provider echoes the "state" back on an error response too (RFC 6749,
        // Section 4.1.2.1), which is what makes validating it first harmless
        $state = bin2hex(random_bytes(16));

        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?error=access_denied&error_description=User+denied+access&state='.$state);
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => 'nonce',
            'code_verifier' => 'verifier',
        ]);
        $request->setSession($session);

        try {
            $authenticator->authenticate($request);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException $e) {
            $this->assertSame('OIDC provider returned an error: "User denied access"', $e->getMessage());
        }

        // the matched attempt was the only one, so the whole entry is removed
        $this->assertNull($session->get('_security.oidc_login.main.attempt.'.$state));
    }

    public function testAuthenticateValidatesTheStateBeforeTheProviderError()
    {
        // an unauthenticated request must not be able to get its own "error_description"
        // into the exception the failure handler stores in the victim's session
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?error=access_denied&error_description=Forged+message');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateMissingClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['email' => 'test@example.com']);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('"sub" claim');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRejectsNonStringUserInfoSub()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => ['x']]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('"sub" claim');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRejectsUserInfoSubMismatch()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]); // sub => user-42

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn([
            'sub' => 'someone-else',
            'email' => 'test@example.com',
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('does not match the ID token');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateMissingAccessToken()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'id_token' => $idToken,
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('access_token');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateClearsSession()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);
        $authenticator->authenticate($request);

        $session = $request->getSession();
        $this->assertNull($session->get('_security.oidc_login.main.attempt.'.$state));
    }

    public function testOnAuthenticationSuccessClearsPendingAttempts()
    {
        $state1 = bin2hex(random_bytes(16));
        $state2 = bin2hex(random_bytes(16));
        $state3 = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state1, $nonce);

        $passport = $authenticator->authenticate($request);
        $token = $authenticator->createToken($passport, 'main');

        $session = $request->getSession();
        $prefix = '_security.oidc_login.main.';

        $session->set($prefix.'attempt.'.$state2, ['nonce' => bin2hex(random_bytes(16)), 'code_verifier' => bin2hex(random_bytes(32))]);
        $session->set($prefix.'attempt.'.$state3, ['nonce' => bin2hex(random_bytes(16)), 'code_verifier' => bin2hex(random_bytes(32))]);

        $response = new RedirectResponse('https://example.com/success');
        $this->successHandler->method('onAuthenticationSuccess')->willReturn($response);

        $result = $authenticator->onAuthenticationSuccess($request, $token, 'main');

        $this->assertSame($response, $result);

        $attemptKeys = array_filter(array_keys($session->all()), static fn (string $key): bool => str_starts_with($key, $prefix.'attempt.'));
        $this->assertCount(0, $attemptKeys);
    }

    public function testStartRedirectsToProvider()
    {
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $authenticator->start($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $location = $response->getTargetUrl();
        $this->assertStringStartsWith('https://provider.example.com/authorize?', $location);

        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);
        $this->assertSame('code', $params['response_type']);
        $this->assertSame('test-client-id', $params['client_id']);
        $this->assertSame('openid', $params['scope']);
        $this->assertNotEmpty($params['state']);
        $this->assertNotEmpty($params['nonce']);
        $this->assertNotEmpty($params['code_challenge']);
        $this->assertSame('S256', $params['code_challenge_method']);
    }

    public function testStartReAuthenticationForcesTheProviderToPromptAgain()
    {
        $params = $this->startReAuthentication($this->createAuthenticator(), 'previous.id.token');

        $this->assertSame('login', $params['prompt']);
        // the provider is told which End-User to re-authenticate rather than offering a picker
        $this->assertSame('previous.id.token', $params['id_token_hint']);
        // and it stays an ordinary authorization request, so the callback works unchanged
        $this->assertSame('code', $params['response_type']);
        $this->assertNotEmpty($params['state']);
        $this->assertNotEmpty($params['nonce']);
        $this->assertNotEmpty($params['code_challenge']);
    }

    public function testStartReAuthenticationOverridesAConfiguredPrompt()
    {
        // "prompt=none" is the one that would defeat re-authentication entirely, silently
        $params = $this->startReAuthentication($this->createAuthenticator(authorizationParams: ['prompt' => 'none']), 'previous.id.token');

        $this->assertSame('login', $params['prompt']);
    }

    public function testAListenerCannotDefeatAReAuthentication()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) {
            $event->setParam('prompt', 'none');
            $event->removeParam('id_token_hint');
        });

        $params = $this->startReAuthentication($this->createAuthenticator(eventDispatcher: $dispatcher), 'previous.id.token');

        $this->assertSame('login', $params['prompt']);
        $this->assertSame('previous.id.token', $params['id_token_hint']);
    }

    public function testAListenerStillShapesAnOrdinaryAuthorizationRequest()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) {
            $event->setParam('prompt', 'consent');
        });

        $authenticator = $this->createAuthenticator(eventDispatcher: $dispatcher);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $params = $this->parseAuthorizationParams($authenticator->start($request));

        $this->assertSame('consent', $params['prompt']);
        $this->assertArrayNotHasKey('id_token_hint', $params);
    }

    public function testStartReAuthenticationWithoutAPreviousIdToken()
    {
        // the session may have been opened by another authenticator on the same firewall
        $token = new UsernamePasswordToken(new InMemoryUser('wouter', 'password', ['ROLE_USER']), 'main', ['ROLE_USER']);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $params = $this->parseAuthorizationParams($this->createAuthenticator()->startReAuthentication($request, $token));

        $this->assertSame('login', $params['prompt']);
        $this->assertArrayNotHasKey('id_token_hint', $params);
    }

    public function testStartReAuthenticationOmitsTheIdTokenOfAnotherFirewall()
    {
        $params = $this->startReAuthentication($this->createAuthenticator(['firewall_name' => 'admin']), 'previous.id.token');

        $this->assertSame('login', $params['prompt']);
        $this->assertArrayNotHasKey('id_token_hint', $params);
    }

    private function startReAuthentication(OidcLoginAuthenticator $authenticator, string $idToken): array
    {
        $token = new UsernamePasswordToken(new InMemoryUser('wouter', 'password', ['ROLE_USER']), 'main', ['ROLE_USER']);
        $token->setAttribute('oidc_id_token', $idToken);

        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $this->parseAuthorizationParams($authenticator->startReAuthentication($request, $token));
    }

    private function parseAuthorizationParams(Response $response): array
    {
        $this->assertInstanceOf(RedirectResponse::class, $response);

        $params = [];
        parse_str(parse_url($response->getTargetUrl(), \PHP_URL_QUERY), $params);

        return $params;
    }

    #[DataProvider('provideScopes')]
    public function testStartRequestsTheConfiguredScopes(array|string $scope, string $expectedScope)
    {
        $authenticator = $this->createAuthenticator(['scope' => $scope]);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $params = [];
        parse_str(parse_url($authenticator->start($request)->getTargetUrl(), \PHP_URL_QUERY), $params);

        $this->assertSame($expectedScope, $params['scope']);
    }

    public static function provideScopes(): iterable
    {
        yield 'a list' => [['profile', 'email'], 'openid profile email'];
        // an environment variable carries them all in a single value
        yield 'a space-separated string' => [['profile email'], 'openid profile email'];
        yield 'openid on its own' => [['openid'], 'openid'];
        yield 'openid is never requested twice' => [['openid', 'profile'], 'openid profile'];
    }

    public function testStartThrowsWhenAuthorizationEndpointIsMissing()
    {
        $this->discovery = $this->createDiscovery([
            'issuer' => 'https://provider.example.com',
            'token_endpoint' => 'https://provider.example.com/token',
        ]);

        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('does not announce any "authorization_endpoint"');

        $this->createAuthenticator()->start($request);
    }

    public function testStartRejectsAnInsecureAuthorizationEndpoint()
    {
        $this->discovery = $this->createDiscovery([
            'issuer' => 'https://provider.example.com',
            'authorization_endpoint' => 'http://provider.example.com/authorize',
        ]);

        $request = Request::create('/protected');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        try {
            $this->createAuthenticator()->start($request);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('must use HTTPS', $e->getMessage());
        }

        // the endpoint is resolved first, so no attempt was left behind in the session
        $this->assertSame([], array_filter(array_keys($session->all()), static fn (string $key): bool => str_starts_with($key, '_security.oidc_login.main.attempt.')));
    }

    public function testStartStoresStateNonceAndCodeVerifierInSession()
    {
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/protected');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $response = $authenticator->start($request);
        $location = $response->getTargetUrl();

        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $attempt = $session->get('_security.oidc_login.main.attempt.'.$params['state']);
        $this->assertIsArray($attempt);
        $this->assertSame($params['nonce'], $attempt['nonce']);
        $this->assertNotNull($attempt['code_verifier']);
        // the challenge is BASE64URL(SHA256(verifier)) without padding, per RFC 7636, Section 4.2
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $attempt['code_verifier'], true)), '+/', '-_'), '='), $params['code_challenge']);
        // the very redirect URI sent to the provider is the one kept for the token request
        $this->assertSame($params['redirect_uri'], $attempt['redirect_uri']);
    }

    public function testStartSendsANonceShortEnoughForEveryProvider()
    {
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $params = [];
        parse_str(parse_url($authenticator->start($request)->getTargetUrl(), \PHP_URL_QUERY), $params);

        // 256 bits of entropy in the 43 characters base64url takes for them; providers are
        // known to reject longer nonces, 43 being the longest the OpenID Foundation
        // conformance suite itself generates
        $this->assertSame(43, \strlen($params['nonce']));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9\-_]{43}$/', $params['nonce']);
    }

    public function testAuthenticateDoesNotCallUserInfoWhenTheIdTokenHasNoSub()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $claims = $this->buildIdTokenClaims();
        unset($claims['sub']);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdTokenFromClaims(array_merge($claims, ['nonce' => $nonce])),
        ]);
        // an ID token without "sub" is invalid per OIDC Core 1.0, Section 2, so the access
        // token it came with must not be put to any use, the UserInfo request included
        $this->oidcClient->expects($this->never())->method('fetchUserInfo');

        $authenticator = $this->createAuthenticator();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The following claims are mandatory: sub.');

        $authenticator->authenticate($this->createCallbackRequest($state, $nonce));
    }

    public function testAuthenticateDoesNotCallUserInfoWhenTheIdTokenSubIsEmpty()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'sub' => '']),
        ]);
        $this->oidcClient->expects($this->never())->method('fetchUserInfo');

        $authenticator = $this->createAuthenticator();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('the "sub" claim must be a non-empty string');

        $authenticator->authenticate($this->createCallbackRequest($state, $nonce));
    }

    public function testStartWithoutPkce()
    {
        $authenticator = $this->createAuthenticator(['pkce_enabled' => false]);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $location = $authenticator->start($request)->getTargetUrl();
        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $this->assertArrayNotHasKey('code_challenge', $params);
        $this->assertArrayNotHasKey('code_challenge_method', $params);
    }

    public function testStartWithPlainPkce()
    {
        $authenticator = $this->createAuthenticator(['pkce_method' => 'plain']);
        $request = Request::create('/protected');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $location = $authenticator->start($request)->getTargetUrl();
        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $this->assertSame('plain', $params['code_challenge_method']);
        // with "plain", RFC 7636, Section 4.2 sends the verifier itself as the challenge
        $attempt = $session->get('_security.oidc_login.main.attempt.'.$params['state']);
        $this->assertSame($attempt['code_verifier'], $params['code_challenge']);
    }

    public function testAnUnknownPkceMethodIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid PKCE method "unknown"');

        $this->createAuthenticator(['pkce_method' => 'unknown']);
    }

    public function testStartForwardsAuthorizationParams()
    {
        $authenticator = $this->createAuthenticator(authorizationParams: ['prompt' => 'consent', 'ui_locales' => 'fr-FR']);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $location = $authenticator->start($request)->getTargetUrl();
        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $this->assertSame('consent', $params['prompt']);
        $this->assertSame('fr-FR', $params['ui_locales']);
    }

    public function testManagedAuthorizationParamsAreRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The authorization request parameter(s) "state", "code_challenge" are managed by the authenticator');

        $this->createAuthenticator(authorizationParams: ['state' => 'fixed', 'code_challenge' => '', 'prompt' => 'consent']);
    }

    public function testTheDpopKeyIsNotTakenFromTheAuthorizationParams()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The authorization request parameter(s) "dpop_jkt" are managed by the authenticator');

        $this->createAuthenticator(authorizationParams: ['dpop_jkt' => 'another-key-thumbprint']);
    }

    public function testStartDispatchesTheAuthorizationRequestEvent()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) {
            $event->removeParam('prompt');
            $event->setParam('ui_locales', 'es-ES');
        });
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) {
            $event->setParam('login_hint', 'user@example.com');
        });

        $authenticator = $this->createAuthenticator(authorizationParams: ['prompt' => 'consent', 'ui_locales' => 'fr-FR'], eventDispatcher: $dispatcher);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $location = $authenticator->start($request)->getTargetUrl();
        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $this->assertArrayNotHasKey('prompt', $params);
        $this->assertSame('es-ES', $params['ui_locales']);
        $this->assertSame('user@example.com', $params['login_hint']);
        // the managed parameters are still the ones the authenticator computed
        $this->assertSame('code', $params['response_type']);
        $this->assertNotEmpty($params['state']);
    }

    public function testTheAuthorizationRequestEventParamsCanBeReplacedAtOnce()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) {
            $event->setParams(['login_hint' => 'user@example.com']);
        });

        $authenticator = $this->createAuthenticator(authorizationParams: ['prompt' => 'consent', 'ui_locales' => 'fr-FR'], eventDispatcher: $dispatcher);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $location = $authenticator->start($request)->getTargetUrl();
        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $this->assertArrayNotHasKey('prompt', $params);
        $this->assertArrayNotHasKey('ui_locales', $params);
        $this->assertSame('user@example.com', $params['login_hint']);
    }

    public function testTheAuthorizationRequestEventCarriesTheRequestAndFirewallName()
    {
        $dispatched = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) use (&$dispatched) {
            $dispatched = $event;
        });

        $authenticator = $this->createAuthenticator(['firewall_name' => 'oidc'], authorizationParams: ['prompt' => 'consent'], eventDispatcher: $dispatcher);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $authenticator->start($request);

        $this->assertInstanceOf(OidcAuthorizationRequestEvent::class, $dispatched);
        $this->assertSame($request, $dispatched->getRequest());
        $this->assertSame('oidc', $dispatched->getFirewallName());
        $this->assertSame(['prompt' => 'consent'], $dispatched->getParams());
    }

    public function testTheAuthorizationRequestEventCannotSetTheManagedParams()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcAuthorizationRequestEvent::class, static function (OidcAuthorizationRequestEvent $event) {
            $event->setParam('state', 'fixed');
            $event->setParam('redirect_uri', 'https://attacker.example.com');
        });

        $authenticator = $this->createAuthenticator(eventDispatcher: $dispatcher);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('set the authorization request parameter(s) "state", "redirect_uri", which the authenticator manages');

        $authenticator->start($request);
    }

    public function testStartSendsTheConfiguredMaxAge()
    {
        $authenticator = $this->createAuthenticator(['max_age' => 3600]);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $location = $authenticator->start($request)->getTargetUrl();
        $params = [];
        parse_str(parse_url($location, \PHP_URL_QUERY), $params);

        $this->assertSame('3600', $params['max_age']);
    }

    public function testAuthenticateEnforcesMaxAgeAgainstTheAuthTimeClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce, 'auth_time' => time() - 600]);

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->willReturn([
                'access_token' => 'access-123',
                'id_token' => $idToken,
            ]);

        $authenticator = $this->createAuthenticator(['max_age' => 300]);
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('max_age');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateAcceptsARecentAuthTimeWithinMaxAge()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce, 'auth_time' => time() - 30]);

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->willReturn([
                'access_token' => 'access-123',
                'id_token' => $idToken,
            ]);

        $this->oidcClient->expects($this->once())
            ->method('fetchUserInfo')
            ->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(['max_age' => 300]);
        $request = $this->createCallbackRequest($state, $nonce);

        $passport = $authenticator->authenticate($request);

        $this->assertSame('user-42', $passport->getBadge(UserBadge::class)->getUserIdentifier());
    }

    public function testAuthenticatePassesCodeVerifierToExchangeCode()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->with('auth-code', $this->anything(), 'my-verifier')
            ->willReturn([
                'access_token' => 'access-123',
                'id_token' => $idToken,
            ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce, 'my-verifier');

        $authenticator->authenticate($request);
    }

    public function testTheStoredRedirectUriIsReusedAtTheTokenExchange()
    {
        // RFC 6749, Section 4.1.3: the token request must carry the very redirect URI the
        // authorization request used, so the callback request never gets to recompute it
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->expects($this->once())
            ->method('exchangeCode')
            ->with('auth-code', 'https://app.example.com/oidc/callback', $this->anything())
            ->willReturn([
                'access_token' => 'access-123',
                'id_token' => $idToken,
            ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?code=auth-code&state='.$state);
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => $nonce,
            'code_verifier' => 'my-verifier',
            'redirect_uri' => 'https://app.example.com/oidc/callback',
        ]);
        $request->setSession($session);

        $authenticator->authenticate($request);
    }

    public function testAuthenticateMissingIdToken()
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('id_token');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRejectsNonStringIdToken()
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'id_token' => ['x'],
            'access_token' => 'access-123',
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('id_token');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateRejectsNonStringAccessToken()
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'id_token' => $idToken,
            'access_token' => ['x'],
        ]);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('access_token');

        $authenticator->authenticate($request);
    }

    public function testAuthenticateMissingAuthorizationCode()
    {
        $state = bin2hex(random_bytes(16));

        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?state='.$state);
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => 'nonce',
            'code_verifier' => 'verifier',
        ]);
        $request->setSession($session);

        try {
            $authenticator->authenticate($request);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException $e) {
            $this->assertSame('Missing authorization code in OIDC callback.', $e->getMessage());
        }

        $this->assertNull($session->get('_security.oidc_login.main.attempt.'.$state));
    }

    public function testCreateTokenStoresOidcTokens()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce);
        $passport = $authenticator->authenticate($request);

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame($idToken, $token->getAttribute('oidc_id_token'));
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    public function testCreateTokenStoresTheRefreshTokenAndTheAccessTokenExpiry()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce]),
            'refresh_token' => 'refresh-123',
            'expires_in' => 300,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $clock = new MockClock('2026-09-06 12:00:00');
        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame('refresh-123', $token->getAttribute('oauth2_refresh_token'));
        $this->assertSame($clock->now()->getTimestamp() + 300, $token->getAttribute('oauth2_access_token_expires_at'));
    }

    #[Group('time-sensitive')]
    public function testCreateTokenReadsTheTimeWithoutAClock()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce]),
            'expires_in' => 300,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        sleep(60);
        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame(time() + 300, $token->getAttribute('oauth2_access_token_expires_at'));
    }

    public function testCreateTokenStampsTheAuthenticationTimeFromTheAuthTimeClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $clock = new MockClock('2026-09-06 12:00:00');
        $authTime = $clock->now()->getTimestamp() - 3600;

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'auth_time' => $authTime]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        // the silent SSO case: the provider says the user authenticated an hour ago,
        // so IS_AUTHENTICATED_RECENTLY must not treat this login as fresh
        $this->assertSame([AuthenticationMethod::UNSPECIFIED => $authTime], $token->getAuthenticationProofs());
    }

    public function testCreateTokenRecordsTheMethodsOfTheAmrClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $clock = new MockClock('2026-09-06 12:00:00');
        $authTime = $clock->now()->getTimestamp() - 60;

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'auth_time' => $authTime, 'amr' => ['pwd', 'otp']]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame([AuthenticationMethod::PASSWORD => $authTime, AuthenticationMethod::ONE_TIME_PASSWORD => $authTime], $token->getAuthenticationProofs());
    }

    public function testCreateTokenRecordsTheAcrClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'acr' => 'phr']),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame('phr', $token->getAttribute('oidc_acr'));
    }

    public function testCreateTokenReportsAnUnusableAcrClaimAsNull()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'acr' => ['phr']]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertNull($token->getAttribute('oidc_acr'));
    }

    public function testCreateTokenRecordsTheSidClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'sid' => 'session-42']),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame('session-42', $token->getAttribute('oidc_sid'));
    }

    public function testCreateTokenReportsAnUnusableSidClaimAsNull()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'sid' => 42]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertNull($token->getAttribute('oidc_sid'));
    }

    public function testCreateTokenKeepsOnlyTheStringEntriesOfTheAmrClaim()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $clock = new MockClock('2026-09-06 12:00:00');
        $authTime = $clock->now()->getTimestamp() - 60;

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'auth_time' => $authTime, 'amr' => ['pwd', 42]]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame([AuthenticationMethod::PASSWORD => $authTime], $token->getAuthenticationProofs());
    }

    public function testCreateTokenFallsBackToAnUnspecifiedMethodWhenTheAmrClaimIsNotAList()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $clock = new MockClock('2026-09-06 12:00:00');
        $authTime = $clock->now()->getTimestamp() - 60;

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'auth_time' => $authTime, 'amr' => 'pwd']),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame([AuthenticationMethod::UNSPECIFIED => $authTime], $token->getAuthenticationProofs());
    }

    public function testCreateTokenNeverDatesTheAuthenticationTimeInTheFuture()
    {
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $clock = new MockClock('2026-09-06 12:00:00');

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'auth_time' => $clock->now()->getTimestamp() + 86400]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame([AuthenticationMethod::UNSPECIFIED => $clock->now()->getTimestamp()], $token->getAuthenticationProofs());
    }

    public function testCreateTokenLeavesTheAuthenticationTimeUnsetWithoutTheClaim()
    {
        // the claim is only mandatory when "max_age" is requested; without it
        // AuthenticationProofsListener falls back to recording the login instant
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame([], $token->getAuthenticationProofs());
    }

    public function testCreateTokenRecordsTheMethodsOfTheAmrClaimAtTheLoginInstantWithoutTheAuthTimeClaim()
    {
        // without "auth_time", the login instant is all that is known about when, which is
        // what AuthenticationProofsListener would record anyway; the methods are still worth keeping
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));
        $clock = new MockClock('2026-09-06 12:00:00');

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce, 'amr' => ['pwd', 'otp']]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator(clock: $clock);
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertSame([AuthenticationMethod::PASSWORD => $clock->now()->getTimestamp(), AuthenticationMethod::ONE_TIME_PASSWORD => $clock->now()->getTimestamp()], $token->getAuthenticationProofs());
    }

    public function testCreateTokenReportsAMissingRefreshTokenAndExpiryAsNull()
    {
        // a provider only issues a refresh token when it was asked for one, e.g. with the
        // "offline_access" scope, and "expires_in" is optional in RFC 6749, Section 5.1
        $nonce = bin2hex(random_bytes(16));
        $state = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $this->buildIdToken(['nonce' => $nonce]),
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();
        $passport = $authenticator->authenticate($this->createCallbackRequest($state, $nonce));

        $token = $authenticator->createToken($passport, 'main');

        $this->assertNull($token->getAttribute('oauth2_refresh_token'));
        $this->assertNull($token->getAttribute('oauth2_access_token_expires_at'));
    }

    public function testSessionClearedEvenWhenExchangeCodeFails()
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));

        $this->oidcClient->method('exchangeCode')->willThrowException(new \RuntimeException('Token exchange failed'));

        $authenticator = $this->createAuthenticator();
        $request = $this->createCallbackRequest($state, $nonce, 'verifier');

        try {
            $authenticator->authenticate($request);
        } catch (\RuntimeException) {
        }

        $session = $request->getSession();
        $this->assertNull($session->get('_security.oidc_login.main.attempt.'.$state));
    }

    public function testConcurrentLoginsPreserveSeparateAttempts()
    {
        $state1 = bin2hex(random_bytes(16));
        $state2 = bin2hex(random_bytes(16));
        $nonce1 = bin2hex(random_bytes(16));
        $nonce2 = bin2hex(random_bytes(16));
        $codeVerifier1 = bin2hex(random_bytes(32));
        $codeVerifier2 = bin2hex(random_bytes(32));

        $authenticator = $this->createAuthenticator();
        $session = new Session(new MockArraySessionStorage());
        $prefix = '_security.oidc_login.main.';

        $session->set($prefix.'attempt.'.$state1, ['nonce' => $nonce1, 'code_verifier' => $codeVerifier1, 'redirect_uri' => 'http://localhost/oidc/callback']);
        $session->set($prefix.'attempt.'.$state2, ['nonce' => $nonce2, 'code_verifier' => $codeVerifier2, 'redirect_uri' => 'http://localhost/oidc/callback']);

        $idToken1 = $this->buildIdToken(['nonce' => $nonce1]);
        $this->oidcClient->method('exchangeCode')->willReturnOnConsecutiveCalls(
            ['access_token' => 'access-123', 'id_token' => $idToken1],
            ['access_token' => 'access-456', 'id_token' => $this->buildIdToken(['nonce' => $nonce2])]
        );
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $request1 = Request::create('/oidc/callback?code=auth-code-1&state='.$state1);
        $request1->setSession($session);

        $passport1 = $authenticator->authenticate($request1);
        $this->assertSame('user-42', $passport1->getBadge(UserBadge::class)->getUserIdentifier());

        $this->assertNull($session->get($prefix.'attempt.'.$state1));
        $attempt2 = $session->get($prefix.'attempt.'.$state2);
        $this->assertSame($nonce2, $attempt2['nonce']);
        $this->assertSame($codeVerifier2, $attempt2['code_verifier']);
    }

    public function testFifoCapRemovesOldestAttempts()
    {
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/protected');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        $prefix = '_security.oidc_login.main.';

        // Collect states from 6 start() calls (MAX_CONCURRENT_ATTEMPTS + 1)
        $states = [];
        for ($i = 0; $i < 6; ++$i) {
            $response = $authenticator->start($request);
            parse_str(parse_url($response->getTargetUrl(), \PHP_URL_QUERY), $params);
            $states[] = $params['state'];
        }

        $attemptKeys = array_filter(array_keys($session->all()), static fn (string $key): bool => str_starts_with($key, $prefix.'attempt.'));
        $this->assertCount(5, $attemptKeys);

        $this->assertNull($session->get($prefix.'attempt.'.$states[0]));

        $request2 = Request::create('/oidc/callback?code=auth-code&state='.$states[0]);
        $request2->setSession($session);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state parameter.');

        $authenticator->authenticate($request2);
    }

    public function testReplayProtectionFailsOnConsumedAttempt()
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $idToken = $this->buildIdToken(['nonce' => $nonce]);

        $this->oidcClient->method('exchangeCode')->willReturn([
            'access_token' => 'access-123',
            'id_token' => $idToken,
        ]);
        $this->oidcClient->method('fetchUserInfo')->willReturn(['sub' => 'user-42']);

        $authenticator = $this->createAuthenticator();

        $session = new Session(new MockArraySessionStorage());
        $prefix = '_security.oidc_login.main.';
        $session->set($prefix.'attempt.'.$state, [
            'nonce' => $nonce,
            'code_verifier' => bin2hex(random_bytes(32)),
            'redirect_uri' => 'http://localhost/oidc/callback',
        ]);

        $request1 = Request::create('/oidc/callback?code=auth-code&state='.$state);
        $request1->setSession($session);

        $authenticator->authenticate($request1);

        $request2 = Request::create('/oidc/callback?code=auth-code&state='.$state);
        $request2->setSession($session);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid OIDC state parameter.');

        $authenticator->authenticate($request2);
    }

    public function testMissingNonceInAttemptFails()
    {
        $state = bin2hex(random_bytes(16));

        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?code=auth-code&state='.$state);
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => '',
            'code_verifier' => 'verifier',
        ]);
        $request->setSession($session);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing OIDC nonce in session.');

        $authenticator->authenticate($request);
    }

    public function testProviderErrorPreservesOtherAttempts()
    {
        $state1 = bin2hex(random_bytes(16));
        $state2 = bin2hex(random_bytes(16));

        $authenticator = $this->createAuthenticator();
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state1, ['nonce' => 'nonce-1', 'code_verifier' => 'verifier-1']);
        $session->set('_security.oidc_login.main.attempt.'.$state2, ['nonce' => 'nonce-2', 'code_verifier' => 'verifier-2']);

        $request1 = Request::create('/oidc/callback?error=access_denied&state='.$state1);
        $request1->setSession($session);

        try {
            $authenticator->authenticate($request1);
            $this->fail('Expected AuthenticationException to be thrown.');
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('OIDC provider returned an error', $e->getMessage());
        }

        $this->assertNull($session->get('_security.oidc_login.main.attempt.'.$state1));
        $this->assertIsArray($session->get('_security.oidc_login.main.attempt.'.$state2));
    }

    public function testInvalidStateErrorMessageSameForEmptySessionAndUnknownState()
    {
        $authenticator = $this->createAuthenticator();

        // an empty session and an unknown state must fail with the very same message,
        // so the response does not reveal whether a login was pending
        $request1 = Request::create('/oidc/callback?code=attacker-code&state=forged');
        $request1->setSession(new Session(new MockArraySessionStorage()));

        try {
            $authenticator->authenticate($request1);
            $this->fail('Expected AuthenticationException to be thrown.');
        } catch (AuthenticationException $e) {
            $this->assertSame('Invalid OIDC state parameter.', $e->getMessage());
        }

        $request2 = Request::create('/oidc/callback?code=attacker-code&state=forged');
        $session2 = new Session(new MockArraySessionStorage());
        $session2->set('_security.oidc_login.main.attempt.some-other-state', ['nonce' => 'nonce', 'code_verifier' => 'verifier']);
        $request2->setSession($session2);

        try {
            $authenticator->authenticate($request2);
            $this->fail('Expected AuthenticationException to be thrown.');
        } catch (AuthenticationException $e) {
            $this->assertSame('Invalid OIDC state parameter.', $e->getMessage());
        }
    }

    public function testMissingCodeVerifierInAttemptFails()
    {
        $state = bin2hex(random_bytes(16));

        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?code=auth-code&state='.$state);
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => 'nonce',
            'code_verifier' => '',
        ]);
        $request->setSession($session);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing PKCE code verifier in session.');

        $authenticator->authenticate($request);
    }

    public function testMissingRedirectUriInAttemptFails()
    {
        $state = bin2hex(random_bytes(16));

        $authenticator = $this->createAuthenticator();
        $request = Request::create('/oidc/callback?code=auth-code&state='.$state);
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => 'nonce',
            'code_verifier' => 'verifier',
            'redirect_uri' => '',
        ]);
        $request->setSession($session);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing OIDC redirect URI in session.');

        $authenticator->authenticate($request);
    }

    private function createCallbackRequest(string $state, string $nonce, ?string $codeVerifier = null, array $query = []): Request
    {
        $request = Request::create('/oidc/callback?'.http_build_query(['code' => 'auth-code', 'state' => $state] + $query));
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $prefix = '_security.oidc_login.main.';
        $session->set($prefix.'attempt.'.$state, [
            'nonce' => $nonce,
            'code_verifier' => $codeVerifier ?? bin2hex(random_bytes(32)),
            'redirect_uri' => 'http://localhost/oidc/callback',
        ]);

        return $request;
    }

    /**
     * The same callback, posted instead of being followed as a redirect.
     *
     * This is what the self-submitting page of the "form_post" response mode sends.
     */
    private function createPostedCallbackRequest(string $state, string $nonce, array $extraParameters = []): Request
    {
        $request = Request::create('/oidc/callback', 'POST', ['code' => 'auth-code', 'state' => $state] + $extraParameters);
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $session->set('_security.oidc_login.main.attempt.'.$state, [
            'nonce' => $nonce,
            'code_verifier' => bin2hex(random_bytes(32)),
            'redirect_uri' => 'http://localhost/oidc/callback',
        ]);

        return $request;
    }

    private function buildIdToken(array $extraClaims = []): string
    {
        return $this->buildIdTokenFromClaims($this->buildIdTokenClaims($extraClaims));
    }

    /**
     * The claims as given, for the tests that need one of the defaults to be absent.
     */
    private function buildIdTokenFromClaims(array $claims): string
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode('fake-signature'), '+/', '-_'), '=');

        return $header.'.'.$payload.'.'.$signature;
    }

    private function buildIdTokenClaims(array $extraClaims = []): array
    {
        return array_merge([
            'iss' => 'https://provider.example.com',
            'aud' => 'test-client-id',
            'sub' => 'user-42',
            'exp' => time() + 3600,
            'iat' => time(),
        ], $extraClaims);
    }

    /**
     * An ID token really signed with the key the provider publishes below.
     */
    private function buildSignedIdToken(array $extraClaims = []): string
    {
        return (new CompactSerializer())->serialize(
            (new JWSBuilder(new AlgorithmManager([new ES256()])))
                ->withPayload(json_encode($this->buildIdTokenClaims($extraClaims)))
                // tip: use https://mkjwk.org/ to generate a JWK
                ->addSignature(new JWK([
                    'kty' => 'EC',
                    'crv' => 'P-256',
                    'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
                    'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
                    'd' => 'iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220',
                ]), ['alg' => 'ES256', 'kid' => 'signing-key'])
                ->build()
        );
    }

    /**
     * The very same claims, carrying a signature the provider key does not verify.
     */
    private function buildForgedIdToken(array $extraClaims = []): string
    {
        [$header, $payload] = explode('.', $this->buildSignedIdToken($extraClaims));

        return $header.'.'.$payload.'.'.rtrim(strtr(base64_encode('forged-signature'), '+/', '-_'), '=');
    }

    /**
     * The "alg": "none" token of RFC 7519, Section 6: a JWS with no signature at all.
     */
    private function buildUnsecuredIdToken(array $extraClaims = []): string
    {
        $encode = static fn (array $value): string => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');

        return $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode($this->buildIdTokenClaims($extraClaims)).'.';
    }

    private function createSignatureVerifier(): OidcSignatureVerifier
    {
        return new OidcSignatureVerifier(
            $this->discovery,
            new ArrayAdapter(),
            new MockHttpClient(new JsonMockResponse(['keys' => [[
                'kid' => 'signing-key',
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
                'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
                'use' => 'sig',
                'alg' => 'ES256',
            ]]])),
            ['ES256'],
        );
    }

    /**
     * A public client sends no secret, so PKCE is all that binds the code to it.
     *
     * The option that turns PKCE off cannot apply to such a client.
     */
    public function testRejectsAPublicClientWithoutPkce()
    {
        $this->oidcClient->method('getClientAuthenticationMethod')->willReturn('none');
        $authenticator = $this->createAuthenticator(['pkce_enabled' => false], signatureVerifier: $this->createSignatureVerifier());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('PKCE cannot be disabled for a public OIDC client');

        $authenticator->start($this->createRequestWithSession('/protected'));
    }

    /**
     * Without the signature check, only TLS ties the ID token to the provider.
     *
     * That is too little for a client that has nothing but PKCE protecting its code
     * exchange.
     */
    public function testRejectsAPublicClientThatDoesNotVerifyTheIdTokenSignature()
    {
        $this->oidcClient->method('getClientAuthenticationMethod')->willReturn('none');
        $authenticator = $this->createAuthenticator();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The ID token signature must be verified for a public OIDC client');

        $authenticator->authenticate($this->createRequestWithSession('/oidc/callback?code=code&state=state'));
    }

    public function testAPublicClientIsAcceptedWithPkceAndTheSignatureCheck()
    {
        $this->oidcClient->method('getClientAuthenticationMethod')->willReturn('none');
        $authenticator = $this->createAuthenticator(signatureVerifier: $this->createSignatureVerifier());

        $this->assertInstanceOf(RedirectResponse::class, $authenticator->start($this->createRequestWithSession('/protected')));
    }

    public function testCreatingTheAuthenticatorDoesNotUseTheClient()
    {
        $this->oidcClient->expects($this->never())->method('getClientAuthenticationMethod');

        $this->createAuthenticator(['pkce_enabled' => false]);
    }

    /**
     * A confidential client authenticates at the token endpoint.
     *
     * OIDC Core 1.0, Section 3.1.3.7, item 6 lets it rely on that request alone.
     */
    public function testAConfidentialClientMayTurnBothOff()
    {
        $this->oidcClient->method('getClientAuthenticationMethod')->willReturn('client_secret_basic');
        $authenticator = $this->createAuthenticator(['pkce_enabled' => false]);

        $this->assertInstanceOf(RedirectResponse::class, $authenticator->start($this->createRequestWithSession('/protected')));
    }

    /**
     * RFC 9449, Section 10: the code is bound to the key before it exists.
     *
     * The thumbprint names the key without carrying it, which is what lets it travel in a
     * front channel, so that a code stolen from the redirect cannot be exchanged by whoever
     * does not hold the key.
     */
    public function testStartNamesTheDpopKeyWhenTheFirewallBindsToOne()
    {
        $proofFactory = new DpopProofFactory(new JWK(self::DPOP_JWK), 'ES256');
        $authenticator = $this->createAuthenticator(dpopProofFactory: $proofFactory);
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $authenticator->start($request);

        $params = [];
        parse_str(parse_url($response->getTargetUrl(), \PHP_URL_QUERY), $params);
        $this->assertSame($proofFactory->getKeyThumbprint(), $params['dpop_jkt']);
    }

    public function testStartNamesNoDpopKeyWhenTheFirewallBindsToNone()
    {
        $authenticator = $this->createAuthenticator();
        $request = Request::create('/protected');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = $authenticator->start($request);

        $params = [];
        parse_str(parse_url($response->getTargetUrl(), \PHP_URL_QUERY), $params);
        $this->assertArrayNotHasKey('dpop_jkt', $params);
    }

    /**
     * RFC 9126, Section 4: the browser only carries the reference the provider answered the pushed request with.
     */
    public function testStartPushesTheAuthorizationRequestWhenConfiguredTo()
    {
        $pushed = null;
        $this->oidcClient->expects($this->once())
            ->method('request')
            ->with('pushed_authorization_request_endpoint', $this->callback(static function (array $body) use (&$pushed): bool {
                $pushed = $body;

                return true;
            }))
            ->willReturn(self::createPushedAuthorizationResponse(['request_uri' => 'urn:ietf:params:oauth:request_uri:6esc_11ACC5bwc014ltc14eY22c', 'expires_in' => 60]));

        $authenticator = $this->createAuthenticator(['pushed_authorization_requests' => true], authorizationParams: ['ui_locales' => 'fr']);
        $request = Request::create('/protected');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $response = $authenticator->start($request);

        $this->assertSame('https://provider.example.com/authorize?client_id=test-client-id&request_uri=urn%3Aietf%3Aparams%3Aoauth%3Arequest_uri%3A6esc_11ACC5bwc014ltc14eY22c', $response->getTargetUrl());
        $this->assertArrayNotHasKey('client_id', $pushed);
        $this->assertSame('code', $pushed['response_type']);
        $this->assertSame('openid', $pushed['scope']);
        $this->assertSame('fr', $pushed['ui_locales']);
        $this->assertSame('S256', $pushed['code_challenge_method']);
        $attempt = $session->get('_security.oidc_login.main.attempt.'.$pushed['state']);
        $this->assertSame($pushed['nonce'], $attempt['nonce']);
        $this->assertSame($pushed['redirect_uri'], $attempt['redirect_uri']);
        $this->assertSame($pushed['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $attempt['code_verifier'], true)), '+/', '-_'), '='));
    }

    public function testStartPushesTheAuthorizationRequestWhenTheProviderRequiresIt()
    {
        $this->discovery = $this->createDiscovery([
            'issuer' => 'https://provider.example.com',
            'authorization_endpoint' => 'https://provider.example.com/authorize',
            'pushed_authorization_request_endpoint' => 'https://provider.example.com/par',
            'require_pushed_authorization_requests' => true,
        ]);
        $this->oidcClient->expects($this->once())
            ->method('request')
            ->with('pushed_authorization_request_endpoint')
            ->willReturn(self::createPushedAuthorizationResponse(['request_uri' => 'urn:example:request', 'expires_in' => 60]));

        $params = $this->parseAuthorizationParams($this->createAuthenticator()->start($this->createRequestWithSession('/protected')));

        $this->assertSame(['client_id' => 'test-client-id', 'request_uri' => 'urn:example:request'], $params);
    }

    public function testStartSendsTheAuthorizationRequestInTheUrlWhenNothingAsksForAPush()
    {
        $this->discovery = $this->createDiscovery([
            'issuer' => 'https://provider.example.com',
            'authorization_endpoint' => 'https://provider.example.com/authorize',
            'pushed_authorization_request_endpoint' => 'https://provider.example.com/par',
            'require_pushed_authorization_requests' => false,
        ]);
        $this->oidcClient->expects($this->never())->method('request');

        $params = $this->parseAuthorizationParams($this->createAuthenticator()->start($this->createRequestWithSession('/protected')));

        $this->assertArrayNotHasKey('request_uri', $params);
        $this->assertSame('code', $params['response_type']);
    }

    public function testReAuthenticationPushesTheParametersItForces()
    {
        $pushed = null;
        $this->oidcClient->expects($this->once())
            ->method('request')
            ->with('pushed_authorization_request_endpoint', $this->callback(static function (array $body) use (&$pushed): bool {
                $pushed = $body;

                return true;
            }))
            ->willReturn(self::createPushedAuthorizationResponse(['request_uri' => 'urn:example:request', 'expires_in' => 60]));

        $params = $this->startReAuthentication($this->createAuthenticator(['pushed_authorization_requests' => true]), 'previous.id.token');

        $this->assertSame(['client_id' => 'test-client-id', 'request_uri' => 'urn:example:request'], $params);
        $this->assertSame('login', $pushed['prompt']);
        $this->assertSame('previous.id.token', $pushed['id_token_hint']);
    }

    #[DataProvider('provideRejectedPushedAuthorizationResponses')]
    public function testStartFailsWhenThePushedAuthorizationRequestIsNotAccepted(\Closure $createResponse, string $expectedMessage)
    {
        $response = $createResponse();
        $method = $this->oidcClient->expects($this->once())->method('request');
        $response instanceof \Throwable ? $method->willThrowException($response) : $method->willReturn($response);

        $request = Request::create('/protected');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        try {
            $this->createAuthenticator(['pushed_authorization_requests' => true])->start($request);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException $e) {
            $this->assertStringStartsWith($expectedMessage, $e->getMessage());
        }

        $this->assertSame([], array_filter(array_keys($session->all()), static fn (string $key): bool => str_starts_with($key, '_security.oidc_login.main.attempt.')));
    }

    public static function provideRejectedPushedAuthorizationResponses(): iterable
    {
        yield 'an error response, RFC 9126 Section 2.3' => [static fn () => self::createPushedAuthorizationResponse(['error' => 'invalid_request'], 400), 'The OIDC provider refused the pushed authorization request with HTTP 400 and the "invalid_request" error.'];
        yield 'an error response without an error code' => [static fn () => self::createPushedAuthorizationResponse([], 503), 'The OIDC provider refused the pushed authorization request with HTTP 503.'];
        yield 'a success that is not a creation' => [static fn () => self::createPushedAuthorizationResponse(['request_uri' => 'urn:example:request', 'expires_in' => 60], 200), 'The OIDC provider refused the pushed authorization request with HTTP 200.'];
        yield 'no request URI' => [static fn () => self::createPushedAuthorizationResponse(['expires_in' => 60]), 'The OIDC provider answered the pushed authorization request without a "request_uri".'];
        yield 'an empty request URI' => [static fn () => self::createPushedAuthorizationResponse(['request_uri' => '', 'expires_in' => 60]), 'The OIDC provider answered the pushed authorization request without a "request_uri".'];
        yield 'a body that is not JSON' => [static fn () => (new MockHttpClient(new MockResponse('<html>', ['http_code' => 201])))->request('POST', 'https://provider.example.com/par'), 'The OIDC pushed authorization request failed: "Syntax error'];
        yield 'the provider cannot be reached' => [static fn () => new TransportException('Connection refused'), 'The OIDC pushed authorization request failed: "Connection refused"'];
    }

    private static function createPushedAuthorizationResponse(array $body, int $statusCode = 201): ResponseInterface
    {
        return (new MockHttpClient(new JsonMockResponse($body, ['http_code' => $statusCode])))->request('POST', 'https://provider.example.com/par');
    }

    private function createRequestWithSession(string $uri): Request
    {
        $request = Request::create($uri);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function createAuthenticator(array $options = [], ?UserProviderInterface $userProvider = null, array $authorizationParams = [], ?OidcSignatureVerifier $signatureVerifier = null, ?ClockInterface $clock = null, ?EventDispatcherInterface $eventDispatcher = null, ?DpopProofFactory $dpopProofFactory = null): OidcLoginAuthenticator
    {
        return new OidcLoginAuthenticator(
            new HttpUtils(),
            $userProvider ?? new OidcUserProvider(),
            $this->oidcClient,
            $this->discovery,
            new OidcIdToken(new Clock()),
            'test-client-id',
            $this->successHandler,
            $this->failureHandler,
            $options,
            $authorizationParams,
            $signatureVerifier,
            $clock,
            $eventDispatcher,
            $dpopProofFactory,
        );
    }

    #[DataProvider('provideSensitiveParameters')]
    public function testTheTokensItHandlesAreSensitiveParameters(string $method, string $parameter)
    {
        $this->assertNotEmpty((new \ReflectionParameter([OidcLoginAuthenticator::class, $method], $parameter))->getAttributes(\SensitiveParameter::class));
    }

    public static function provideSensitiveParameters(): iterable
    {
        yield 'exchangeAuthorizationCode() $code' => ['exchangeAuthorizationCode', 'code'];
        yield 'exchangeAuthorizationCode() $codeVerifier' => ['exchangeAuthorizationCode', 'codeVerifier'];
        yield 'fetchUserClaims() $accessToken' => ['fetchUserClaims', 'accessToken'];
        yield 'deriveCodeChallenge() $codeVerifier' => ['deriveCodeChallenge', 'codeVerifier'];
    }
}
