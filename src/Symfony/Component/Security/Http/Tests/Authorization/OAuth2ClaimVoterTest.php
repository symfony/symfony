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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AccessTokenAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Authorization\OAuth2ClaimVoter;

class OAuth2ClaimVoterTest extends TestCase
{
    #[DataProvider('provideVotes')]
    public function testVote(array $claims, array $attributes, int $expected)
    {
        $this->assertSame($expected, (new OAuth2ClaimVoter())->vote($this->createToken($claims), null, $attributes));
    }

    public static function provideVotes(): iterable
    {
        yield 'a role the token holds' => [['roles' => ['editor', 'admin']], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_GRANTED];
        yield 'a group the token holds' => [['groups' => ['staff']], ['OAUTH2_GROUP(staff)'], VoterInterface::ACCESS_GRANTED];
        yield 'an entitlement the token holds' => [['entitlements' => ['reports']], ['OAUTH2_ENTITLEMENT(reports)'], VoterInterface::ACCESS_GRANTED];
        yield 'a role the token does not hold' => [['roles' => ['editor']], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_DENIED];
        yield 'a token holding no such claim' => [['sub' => 'john'], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_DENIED];
        yield 'values are case-sensitive' => [['roles' => ['admin']], ['OAUTH2_ROLE(Admin)'], VoterInterface::ACCESS_DENIED];

        yield 'each claim is read on its own' => [['groups' => ['admin']], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_DENIED];
        yield 'a value holding spaces' => [['groups' => ['Tour Guides']], ['OAUTH2_GROUP(Tour Guides)'], VoterInterface::ACCESS_GRANTED];
        yield 'spaces are not separators' => [['roles' => ['editor', 'admin']], ['OAUTH2_ROLE(editor admin)'], VoterInterface::ACCESS_DENIED];
        yield 'nor are they trimmed' => [['roles' => ['admin']], ['OAUTH2_ROLE( admin )'], VoterInterface::ACCESS_DENIED];

        yield 'the value of a SCIM multi-valued attribute' => [['groups' => [['value' => 'e9e30dba', 'display' => 'Tour Guides']]], ['OAUTH2_GROUP(e9e30dba)'], VoterInterface::ACCESS_GRANTED];
        yield 'never its display label' => [['groups' => [['value' => 'e9e30dba', 'display' => 'Tour Guides']]], ['OAUTH2_GROUP(Tour Guides)'], VoterInterface::ACCESS_DENIED];
        yield 'strings and SCIM values mixed' => [['roles' => ['editor', ['value' => 'admin']]], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_GRANTED];
        yield 'a claim holding a single string' => [['roles' => 'admin'], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_GRANTED];
        yield 'a single string is not split' => [['roles' => 'editor admin'], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_DENIED];
        yield 'a SCIM value outside of a list' => [['roles' => ['value' => 'admin']], ['OAUTH2_ROLE(admin)'], VoterInterface::ACCESS_DENIED];
        yield 'values that are not strings' => [['roles' => [42, null, ['value' => 42], ['display' => 'admin']]], ['OAUTH2_ROLE(42)'], VoterInterface::ACCESS_DENIED];

        yield 'any of several attributes is enough' => [['roles' => ['editor']], ['OAUTH2_ROLE(admin)', 'OAUTH2_ROLE(editor)'], VoterInterface::ACCESS_GRANTED];
        yield 'none of several attributes is held' => [['roles' => ['editor']], ['OAUTH2_ROLE(admin)', 'OAUTH2_GROUP(staff)'], VoterInterface::ACCESS_DENIED];

        yield 'a role attribute is left to the role voter' => [['roles' => ['admin']], ['ROLE_ADMIN'], VoterInterface::ACCESS_ABSTAIN];
        yield 'a scope attribute is left to the scope voter' => [['roles' => ['admin']], ['OAUTH2_SCOPE(admin)'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute merely starting like a claim one' => [['roles' => ['admin']], ['OAUTH2_ROLE_admin'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute that is not a string' => [['roles' => ['admin']], [new \stdClass()], VoterInterface::ACCESS_ABSTAIN];
        yield 'nothing between the parentheses' => [['roles' => ['']], ['OAUTH2_ROLE()'], VoterInterface::ACCESS_ABSTAIN];
        yield 'the closing parenthesis is missing' => [['roles' => ['admin']], ['OAUTH2_ROLE(admin'], VoterInterface::ACCESS_ABSTAIN];
        yield 'trailing characters' => [['roles' => ['admin']], ['OAUTH2_ROLE(admin)x'], VoterInterface::ACCESS_ABSTAIN];
        yield 'a doubled closing parenthesis belongs to the value' => [['roles' => ['admin)']], ['OAUTH2_ROLE(admin))'], VoterInterface::ACCESS_GRANTED];
        yield 'no attribute at all' => [['roles' => ['admin']], [], VoterInterface::ACCESS_ABSTAIN];
    }

    public function testVoteReportsTheValuesItDecidedOn()
    {
        $voter = new OAuth2ClaimVoter();

        $voter->vote($this->createToken(['roles' => ['admin']]), null, ['OAUTH2_ROLE(admin)'], $vote = new Vote());
        $this->assertSame(['The "roles" claim of the access token holds "admin".'], $vote->reasons);

        $voter->vote($this->createToken(['roles' => ['editor']]), null, ['OAUTH2_ROLE(admin)', 'OAUTH2_GROUP(staff)'], $vote = new Vote());
        $this->assertSame(['The access token does not hold "admin" in its "roles" claim, "staff" in its "groups" claim.'], $vote->reasons);

        $voter->vote($this->createToken(['roles' => ['admin']]), null, ['ROLE_ADMIN'], $vote = new Vote());
        $this->assertSame([], $vote->reasons);
    }

    public function testVoteDeniesATokenCarryingNoClaimsAttribute()
    {
        $token = new PostAuthenticationToken(new InMemoryUser('john', null), 'main', []);

        $this->assertSame(VoterInterface::ACCESS_DENIED, (new OAuth2ClaimVoter())->vote($token, null, ['OAUTH2_ROLE(admin)']));
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, (new OAuth2ClaimVoter())->vote($token, null, ['ROLE_ADMIN']));
    }

    public function testVoteDeniesAClaimsAttributeThatIsNotAnArray()
    {
        $token = new PostAuthenticationToken(new InMemoryUser('john', null), 'main', []);
        $token->setAttribute(AccessTokenAuthenticator::CLAIMS_ATTRIBUTE, 'admin');

        $this->assertSame(VoterInterface::ACCESS_DENIED, (new OAuth2ClaimVoter())->vote($token, null, ['OAUTH2_ROLE(admin)']));
    }

    public function testSupportsAttribute()
    {
        $voter = new OAuth2ClaimVoter();

        $this->assertTrue($voter->supportsAttribute('OAUTH2_ROLE(admin)'));
        $this->assertTrue($voter->supportsAttribute('OAUTH2_GROUP(staff)'));
        $this->assertTrue($voter->supportsAttribute('OAUTH2_ENTITLEMENT(reports)'));
        $this->assertFalse($voter->supportsAttribute('OAUTH2_SCOPE(openid)'));
        $this->assertFalse($voter->supportsAttribute('ROLE_ADMIN'));
        $this->assertTrue($voter->supportsType('string'));
    }

    private function createToken(array $claims): TokenInterface
    {
        $token = new PostAuthenticationToken(new InMemoryUser('john', null), 'main', []);
        $token->setAttribute(AccessTokenAuthenticator::CLAIMS_ATTRIBUTE, $claims);

        return $token;
    }
}
