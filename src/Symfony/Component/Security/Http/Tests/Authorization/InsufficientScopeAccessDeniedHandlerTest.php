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
use Symfony\Component\Security\Http\Authorization\InsufficientScopeAccessDeniedHandler;
use Symfony\Component\Security\Http\Authorization\OAuth2ScopeVoter;

class InsufficientScopeAccessDeniedHandlerTest extends TestCase
{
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
}
