<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Authorization;

use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\AccessToken\SenderConstraintInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\Authorization\InsufficientScopeAccessDeniedHandler;
use Symfony\Component\Security\Http\Authorization\OAuth2ScopeVoter;
use Symfony\Component\Security\Http\Authorization\OAuth2UserAuthenticationVoter;

class InsufficientScopeAccessDeniedHandlerTest extends TestCase
{
    private const USER_AUTHENTICATION_ERROR_DESCRIPTION = 'The authentication event associated with the access token presented with the request does not meet the authentication requirements of the protected resource.';

    public function testMissingScope()
    {
        $response = (new InsufficientScopeAccessDeniedHandler('My API'))->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(profile:read)']));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame('Bearer realm="My API",error="insufficient_scope",error_description="The request requires higher privileges than provided by the access token.",scope="profile:read"', $response->headers->get('WWW-Authenticate'));
    }

    public function testTheBodyIsTheErrorDescription()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(profile:read)']));

        $this->assertSame('The request requires higher privileges than provided by the access token.', $response->getContent());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
    }

    public function testTheRealmIsOptional()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(profile:read)']));

        $this->assertSame('Bearer error="insufficient_scope",error_description="The request requires higher privileges than provided by the access token.",scope="profile:read"', $response->headers->get('WWW-Authenticate'));
    }

    public function testEveryRequiredScopeIsReportedOnce()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(openid profile:read)', 'ROLE_USER', 'OAUTH2_SCOPE(openid)']));

        $this->assertStringEndsWith('scope="openid profile:read"', $response->headers->get('WWW-Authenticate'));
    }

    public function testADenialNoScopeTookPartInIsLeftAlone()
    {
        $handler = new InsufficientScopeAccessDeniedHandler();

        $this->assertNull($handler->handle(Request::create('/test'), $this->createException(['ROLE_USER'])));
        $this->assertNull($handler->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE_profile:read'])));
        $this->assertNull($handler->handle(Request::create('/test'), $this->createException([])));
        $this->assertNull($handler->handle(Request::create('/test'), $this->createException([new \stdClass()])));
    }

    public function testTheReportedScopesAreTheOnesTheAttributesRequire()
    {
        $handler = new InsufficientScopeAccessDeniedHandler();

        $this->assertStringEndsWith('scope="openid profile:read"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(openid profile:read)']))->headers->get('WWW-Authenticate'));
        $this->assertStringEndsWith('scope="profile:read openid"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(profile:read openid)']))->headers->get('WWW-Authenticate'));
    }

    public function testTheChallengeNamesTheSchemeTheTokensOfTheFirewallArePresentedUnder()
    {
        $senderConstraint = $this->createStub(SenderConstraintInterface::class);
        $senderConstraint
            ->method('getChallenge')
            ->willReturn(['DPoP', ['algs' => 'ES256']]);

        $handler = new InsufficientScopeAccessDeniedHandler(null, null, null, $senderConstraint);

        $this->assertSame('DPoP error="insufficient_scope",error_description="The request requires higher privileges than provided by the access token.",scope="openid"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(openid)']))->headers->get('WWW-Authenticate'));
    }

    public function testTheScopesTheChecksOfADenyingExpressionMissedAreReported()
    {
        $exception = $this->createException([new Expression("is_granted('OAUTH2_SCOPE(profile:write)') or is_granted('OAUTH2_SCOPE(admin:manage)')")], [
            self::createVote(VoterInterface::ACCESS_DENIED, nestedVotes: [
                self::createVote(VoterInterface::ACCESS_DENIED, ['profile:write']),
                self::createVote(VoterInterface::ACCESS_DENIED, ['admin:manage']),
            ]),
        ]);

        $this->assertStringEndsWith('scope="profile:write admin:manage"', (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception)->headers->get('WWW-Authenticate'));
    }

    public function testADenyingExpressionWhoseScopesWereGrantedIsLeftAlone()
    {
        $exception = $this->createException([new Expression("is_granted('OAUTH2_SCOPE(admin:manage)') and is_granted('ROLE_ADMIN')")], [
            self::createVote(VoterInterface::ACCESS_DENIED, nestedVotes: [
                self::createVote(VoterInterface::ACCESS_GRANTED),
                self::createVote(VoterInterface::ACCESS_DENIED),
            ]),
        ]);

        $this->assertNull((new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception));
    }

    public function testTheChecksOfAGrantingVoteAreLeftAlone()
    {
        $exception = $this->createException([new Expression("is_granted('OAUTH2_SCOPE(profile:write)') or is_granted('OAUTH2_SCOPE(openid)')")], [
            self::createVote(VoterInterface::ACCESS_GRANTED, nestedVotes: [
                self::createVote(VoterInterface::ACCESS_DENIED, ['profile:write']),
                self::createVote(VoterInterface::ACCESS_GRANTED),
            ]),
            self::createVote(VoterInterface::ACCESS_DENIED),
        ]);

        $this->assertNull((new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception));
    }

    public function testTheScopesTheDeniedAttributesRequireWinOverTheVotes()
    {
        $exception = $this->createException(['OAUTH2_SCOPE(profile:read)', 'OAUTH2_SCOPE(openid)'], [
            self::createVote(VoterInterface::ACCESS_GRANTED),
            self::createVote(VoterInterface::ACCESS_DENIED, ['openid']),
        ]);

        $this->assertStringEndsWith('scope="profile:read openid"', (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception)->headers->get('WWW-Authenticate'));
    }

    public function testADeniedClassGetsTheUserAuthenticationChallenge()
    {
        $response = (new InsufficientScopeAccessDeniedHandler('My API'))->handle(Request::create('/test'), $this->createException(['OAUTH2_ACR(phrh phr)']));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame('Bearer realm="My API",error="insufficient_user_authentication",error_description="'.self::USER_AUTHENTICATION_ERROR_DESCRIPTION.'",acr_values="phrh phr"', $response->headers->get('WWW-Authenticate'));
    }

    public function testADeniedAgeGetsTheUserAuthenticationChallenge()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_MAX_AGE(300)']));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame('Bearer error="insufficient_user_authentication",error_description="'.self::USER_AUTHENTICATION_ERROR_DESCRIPTION.'",max_age="300"', $response->headers->get('WWW-Authenticate'));
    }

    public function testTheBodyOfTheUserAuthenticationChallengeIsTheErrorDescription()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_ACR(phr)']));

        $this->assertSame(self::USER_AUTHENTICATION_ERROR_DESCRIPTION, $response->getContent());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
    }

    public function testADeniedClassAndADeniedAgeAreAskedTogether()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_MAX_AGE(300)', 'OAUTH2_ACR(phr)']));

        $this->assertStringEndsWith(',acr_values="phr",max_age="300"', $response->headers->get('WWW-Authenticate'));
    }

    public function testEveryDeniedClassIsAskedOnceInTheOrderTheAttributesListThem()
    {
        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $this->createException(['OAUTH2_ACR(phrh phr)', 'ROLE_USER', 'OAUTH2_ACR(phr mfa)']));

        $this->assertStringEndsWith(',acr_values="phrh phr mfa"', $response->headers->get('WWW-Authenticate'));
    }

    public function testTheSmallestDeniedAgeIsAsked()
    {
        $handler = new InsufficientScopeAccessDeniedHandler();

        $this->assertStringEndsWith(',max_age="300"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_MAX_AGE(600)', 'OAUTH2_MAX_AGE(300)', 'OAUTH2_MAX_AGE(900)']))->headers->get('WWW-Authenticate'));
        $this->assertStringEndsWith(',max_age="0"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_MAX_AGE(60)', 'OAUTH2_MAX_AGE(0)']))->headers->get('WWW-Authenticate'));
    }

    public function testTheUserAuthenticationChallengeAlsoNamesTheMissingScopes()
    {
        $response = (new InsufficientScopeAccessDeniedHandler('My API'))->handle(Request::create('/test'), $this->createException(['OAUTH2_SCOPE(profile:write)', 'OAUTH2_MAX_AGE(300)']));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame('Bearer realm="My API",error="insufficient_user_authentication",error_description="'.self::USER_AUTHENTICATION_ERROR_DESCRIPTION.'",scope="profile:write",max_age="300"', $response->headers->get('WWW-Authenticate'));
        $this->assertSame(self::USER_AUTHENTICATION_ERROR_DESCRIPTION, $response->getContent());
    }

    public function testTheUserAuthenticationChallengeNamesTheSchemeTheTokensOfTheFirewallArePresentedUnder()
    {
        $senderConstraint = $this->createStub(SenderConstraintInterface::class);
        $senderConstraint
            ->method('getChallenge')
            ->willReturn(['DPoP', ['algs' => 'ES256']]);

        $handler = new InsufficientScopeAccessDeniedHandler(null, null, null, $senderConstraint);

        $this->assertSame('DPoP error="insufficient_user_authentication",error_description="'.self::USER_AUTHENTICATION_ERROR_DESCRIPTION.'",acr_values="phr"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_ACR(phr)']))->headers->get('WWW-Authenticate'));
    }

    public function testTheUserAuthenticationChallengeAdvertisesTheResourceMetadata()
    {
        $handler = new InsufficientScopeAccessDeniedHandler('My API', null, '/.well-known/oauth-protected-resource');

        $this->assertSame('Bearer realm="My API",error="insufficient_user_authentication",error_description="'.self::USER_AUTHENTICATION_ERROR_DESCRIPTION.'",scope="openid",resource_metadata="http://localhost/.well-known/oauth-protected-resource",acr_values="phr",max_age="300"', $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_ACR(phr)', 'OAUTH2_SCOPE(openid)', 'OAUTH2_MAX_AGE(300)']))->headers->get('WWW-Authenticate'));
    }

    public function testTheClassesAndTheAgeTheChecksOfADenyingExpressionMissedAreAsked()
    {
        $exception = $this->createException([new Expression("is_granted('OAUTH2_ACR(phrh)') or is_granted('OAUTH2_MAX_AGE(600)') or is_granted('OAUTH2_ACR(phr)') or is_granted('OAUTH2_MAX_AGE(300)')")], [
            self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED, [], null, [
                self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED, ['phrh'], 600),
                self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED, ['phr', 'phrh'], 300),
            ]),
        ]);

        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertStringEndsWith(',acr_values="phrh phr",max_age="300"', $response->headers->get('WWW-Authenticate'));
    }

    public function testTheScopesAndTheAgeTheChecksOfADenyingExpressionMissedAreAskedTogether()
    {
        $exception = $this->createException([new Expression("is_granted('OAUTH2_SCOPE(profile:write)') and is_granted('OAUTH2_MAX_AGE(300)')")], [
            self::createVote(VoterInterface::ACCESS_DENIED, [], [
                self::createVote(VoterInterface::ACCESS_DENIED, ['profile:write']),
                self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED, [], 300),
            ]),
        ]);

        $response = (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertStringEndsWith(',scope="profile:write",max_age="300"', $response->headers->get('WWW-Authenticate'));
    }

    public function testTheChecksOfAGrantingVoteAskForNoUserAuthentication()
    {
        $exception = $this->createException([new Expression("is_granted('OAUTH2_MAX_AGE(300)') or is_granted('OAUTH2_ACR(phr)')")], [
            self::createUserAuthenticationVote(VoterInterface::ACCESS_GRANTED, [], null, [
                self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED, [], 300),
                self::createUserAuthenticationVote(VoterInterface::ACCESS_GRANTED),
            ]),
            self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED),
        ]);

        $this->assertNull((new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception));
    }

    public function testTheClassesAndTheAgeTheDeniedAttributesAcceptWinOverTheVotes()
    {
        $exception = $this->createException(['OAUTH2_ACR(phrh)', 'OAUTH2_MAX_AGE(600)'], [
            self::createUserAuthenticationVote(VoterInterface::ACCESS_DENIED, ['phr'], 300),
        ]);

        $this->assertStringEndsWith(',acr_values="phrh",max_age="600"', (new InsufficientScopeAccessDeniedHandler())->handle(Request::create('/test'), $exception)->headers->get('WWW-Authenticate'));
    }

    public function testADenialNoOAuth2AttributeTookPartInIsHandedToTheInnerHandler()
    {
        $inner = $this->createStub(AccessDeniedHandlerInterface::class);
        $inner
            ->method('handle')
            ->willReturn($innerResponse = new Response('Denied by the application.', Response::HTTP_FORBIDDEN));

        $handler = new InsufficientScopeAccessDeniedHandler('My API', $inner);

        $this->assertSame($innerResponse, $handler->handle(Request::create('/test'), $this->createException(['ROLE_ADMIN'])));
        $this->assertSame($innerResponse, $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_MAX_AGE(abc)'])));
        $this->assertSame($innerResponse, $handler->handle(Request::create('/test'), $this->createException(['OAUTH2_ACR()'])));
        $this->assertSame($innerResponse, $handler->handle(Request::create('/test'), $this->createException([])));
    }

    private function createException(array $attributes, ?array $votes = null): AccessDeniedException
    {
        $exception = new AccessDeniedException();
        $exception->setAttributes($attributes);

        if (null !== $votes) {
            $accessDecision = new AccessDecision();
            $accessDecision->isGranted = false;
            $accessDecision->votes = $votes;
            $exception->setAccessDecision($accessDecision);
        }

        return $exception;
    }

    private static function createVote(int $result, array $requiredScopes = [], array $nestedVotes = []): Vote
    {
        $vote = new Vote();
        $vote->result = $result;
        $vote->nestedVotes = $nestedVotes;

        if ($requiredScopes) {
            $vote->extraData[OAuth2ScopeVoter::REQUIRED_SCOPES] = $requiredScopes;
        }

        return $vote;
    }

    private static function createUserAuthenticationVote(int $result, array $acrValues = [], ?int $maxAge = null, array $nestedVotes = []): Vote
    {
        $vote = new Vote();
        $vote->result = $result;
        $vote->nestedVotes = $nestedVotes;

        if ($acrValues) {
            $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_ACR_VALUES] = $acrValues;
        }

        if (null !== $maxAge) {
            $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_MAX_AGE] = $maxAge;
        }

        return $vote;
    }
}
