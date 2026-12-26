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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AccessTokenAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Authorization\OAuth2UserAuthenticationVoter;

class OAuth2UserAuthenticationVoterTest extends TestCase
{
    private const NOW = 1750000000;
    private const ACR = AccessTokenAuthenticator::ACR_ATTRIBUTE;
    private const AUTH_TIME = AccessTokenAuthenticator::AUTH_TIME_ATTRIBUTE;

    #[DataProvider('provideVotes')]
    public function testVote(array $tokenAttributes, array $attributes, int $expected)
    {
        $this->assertSame($expected, self::createVoter()->vote(self::createToken($tokenAttributes), null, $attributes));
    }

    public static function provideVotes(): iterable
    {
        yield 'the class of the token is the one accepted' => [[self::ACR => 'phr'], ['OAUTH2_ACR(phr)'], VoterInterface::ACCESS_GRANTED];
        yield 'the class of the token is the first one accepted' => [[self::ACR => 'phrh'], ['OAUTH2_ACR(phrh phr)'], VoterInterface::ACCESS_GRANTED];
        yield 'the class of the token is the last one accepted' => [[self::ACR => 'phr'], ['OAUTH2_ACR(phrh phr)'], VoterInterface::ACCESS_GRANTED];
        yield 'the class of the token is not accepted' => [[self::ACR => 'pwd'], ['OAUTH2_ACR(phrh phr)'], VoterInterface::ACCESS_DENIED];
        yield 'the token has no class' => [[], ['OAUTH2_ACR(phr)'], VoterInterface::ACCESS_DENIED];
        yield 'classes are case-sensitive' => [[self::ACR => 'PHR'], ['OAUTH2_ACR(phr)'], VoterInterface::ACCESS_DENIED];
        yield 'a class followed by a space' => [[self::ACR => 'phr '], ['OAUTH2_ACR(phr)'], VoterInterface::ACCESS_DENIED];
        yield 'a class preceded by a space' => [[self::ACR => ' phr'], ['OAUTH2_ACR(phr)'], VoterInterface::ACCESS_DENIED];
        yield 'a class equal to an accepted one as a number only' => [[self::ACR => '01'], ['OAUTH2_ACR(1)'], VoterInterface::ACCESS_DENIED];
        yield 'a class that is not a string' => [[self::ACR => true], ['OAUTH2_ACR(phr)'], VoterInterface::ACCESS_DENIED];
        yield 'the classes of an attribute are separated by any run of spaces' => [[self::ACR => 'phr'], ["OAUTH2_ACR(  phrh \t phr )"], VoterInterface::ACCESS_GRANTED];

        yield 'an authentication at the limit' => [[self::AUTH_TIME => self::NOW - 300], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_GRANTED];
        yield 'an authentication a second past the limit' => [[self::AUTH_TIME => self::NOW - 301], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_DENIED];
        yield 'an authentication within the limit' => [[self::AUTH_TIME => self::NOW - 10], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_GRANTED];
        yield 'an authentication right now and no age allowed' => [[self::AUTH_TIME => self::NOW], ['OAUTH2_MAX_AGE(0)'], VoterInterface::ACCESS_GRANTED];
        yield 'an authentication a second ago and no age allowed' => [[self::AUTH_TIME => self::NOW - 1], ['OAUTH2_MAX_AGE(0)'], VoterInterface::ACCESS_DENIED];
        yield 'an authentication time with a fraction' => [[self::AUTH_TIME => self::NOW - 299.5], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_GRANTED];
        yield 'an authentication time in the future counts as now' => [[self::AUTH_TIME => self::NOW + 86400], ['OAUTH2_MAX_AGE(0)'], VoterInterface::ACCESS_GRANTED];
        yield 'the token has no authentication time' => [[], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_DENIED];
        yield 'an authentication time that is a string' => [[self::AUTH_TIME => (string) (self::NOW - 10)], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_DENIED];
        yield 'an authentication time that is infinite' => [[self::AUTH_TIME => \INF], ['OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_DENIED];

        yield 'any of several attributes is enough' => [[self::ACR => 'pwd', self::AUTH_TIME => self::NOW - 10], ['OAUTH2_ACR(phr)', 'OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_GRANTED];
        yield 'none of several attributes is granted' => [[self::ACR => 'pwd', self::AUTH_TIME => self::NOW - 1000], ['OAUTH2_ACR(phr)', 'OAUTH2_MAX_AGE(300)'], VoterInterface::ACCESS_DENIED];

        yield 'an age that is not a number' => [[self::AUTH_TIME => self::NOW], ['OAUTH2_MAX_AGE(abc)'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute holding no age' => [[self::AUTH_TIME => self::NOW], ['OAUTH2_MAX_AGE()'], VoterInterface::ACCESS_ABSTAIN];
        yield 'a negative age' => [[self::AUTH_TIME => self::NOW], ['OAUTH2_MAX_AGE(-1)'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute listing no class' => [[self::ACR => 'phr'], ['OAUTH2_ACR()'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute missing its closing parenthesis' => [[self::ACR => 'phr'], ['OAUTH2_ACR(phr'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute merely starting like a class one' => [[self::ACR => 'phr'], ['OAUTH2_ACR_phr'], VoterInterface::ACCESS_ABSTAIN];
        yield 'a scope attribute is left to the scope voter' => [[self::ACR => 'phr'], ['OAUTH2_SCOPE(phr)'], VoterInterface::ACCESS_ABSTAIN];
        yield 'a role attribute is left to the role voter' => [[self::ACR => 'phr'], ['ROLE_USER'], VoterInterface::ACCESS_ABSTAIN];
        yield 'an attribute that is not a string' => [[self::ACR => 'phr'], [new \stdClass()], VoterInterface::ACCESS_ABSTAIN];
        yield 'no attribute at all' => [[self::ACR => 'phr'], [], VoterInterface::ACCESS_ABSTAIN];
    }

    public function testVoteReportsWhatItDecidedOn()
    {
        $voter = self::createVoter();

        $voter->vote(self::createToken([self::ACR => 'phr']), null, ['OAUTH2_ACR(phrh phr)'], $vote = new Vote());
        $this->assertSame(['The access token was authenticated under "phr".'], $vote->reasons);

        $voter->vote(self::createToken([self::ACR => 'pwd']), null, ['OAUTH2_ACR(phrh phr)', 'OAUTH2_ACR(phr mfa)'], $vote = new Vote());
        $this->assertSame(['The access token was authenticated under "pwd", none of phrh, phr, mfa.'], $vote->reasons);

        $voter->vote(self::createToken([]), null, ['OAUTH2_ACR(phr)'], $vote = new Vote());
        $this->assertSame(['The access token does not tell how the user authenticated.'], $vote->reasons);

        $voter->vote(self::createToken([self::AUTH_TIME => self::NOW - 10]), null, ['OAUTH2_MAX_AGE(300)'], $vote = new Vote());
        $this->assertSame(['The user authenticated within the last 300 seconds.'], $vote->reasons);

        $voter->vote(self::createToken([self::AUTH_TIME => self::NOW - 1000]), null, ['OAUTH2_MAX_AGE(600)', 'OAUTH2_MAX_AGE(300)'], $vote = new Vote());
        $this->assertSame(['The user did not authenticate within the last 300 seconds.'], $vote->reasons);

        $voter->vote(self::createToken([]), null, ['OAUTH2_MAX_AGE(300)'], $vote = new Vote());
        $this->assertSame(['The access token does not tell when the user authenticated.'], $vote->reasons);
    }

    public function testADenyingVoteGivesTheClassesAndTheAgeTheDeniedAttributesAccept()
    {
        $voter = self::createVoter();

        $voter->vote(self::createToken([self::ACR => 'pwd', self::AUTH_TIME => self::NOW - 1000]), null, ['OAUTH2_ACR(phrh phr)', 'OAUTH2_MAX_AGE(600)', 'OAUTH2_ACR(phr mfa)', 'OAUTH2_MAX_AGE(300)', 'OAUTH2_MAX_AGE(900)'], $vote = new Vote());
        $this->assertSame(['phrh', 'phr', 'mfa'], $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_ACR_VALUES]);
        $this->assertSame(300, $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_MAX_AGE]);

        $voter->vote(self::createToken([self::ACR => 'pwd']), null, ['OAUTH2_ACR(phr)'], $vote = new Vote());
        $this->assertSame(['phr'], $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_ACR_VALUES]);
        $this->assertArrayNotHasKey(OAuth2UserAuthenticationVoter::REQUIRED_MAX_AGE, $vote->extraData);

        $voter->vote(self::createToken([]), null, ['OAUTH2_MAX_AGE(0)'], $vote = new Vote());
        $this->assertSame(0, $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_MAX_AGE]);
        $this->assertArrayNotHasKey(OAuth2UserAuthenticationVoter::REQUIRED_ACR_VALUES, $vote->extraData);

        $voter->vote(self::createToken([self::ACR => 'phr']), null, ['OAUTH2_ACR(phr)'], $vote = new Vote());
        $this->assertSame([], $vote->extraData);

        $voter->vote(self::createToken([]), null, ['ROLE_USER'], $vote = new Vote());
        $this->assertSame([], $vote->extraData);
    }

    public function testWithoutAClockTheAgeIsCountedOnTheSystemTime()
    {
        $voter = new OAuth2UserAuthenticationVoter();

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(self::createToken([self::AUTH_TIME => time() - 10]), null, ['OAUTH2_MAX_AGE(300)']));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(self::createToken([self::AUTH_TIME => time() - 1000]), null, ['OAUTH2_MAX_AGE(300)']));
    }

    #[DataProvider('provideRequiredAcrValues')]
    public function testGetRequiredAcrValues(string $attribute, ?array $expected)
    {
        $this->assertSame($expected, OAuth2UserAuthenticationVoter::getRequiredAcrValues($attribute));
    }

    public static function provideRequiredAcrValues(): iterable
    {
        yield 'a single class' => ['OAUTH2_ACR(phr)', ['phr']];
        yield 'several classes, in order' => ['OAUTH2_ACR(phrh phr)', ['phrh', 'phr']];
        yield 'a class that is a URI' => ['OAUTH2_ACR(urn:mace:incommon:iap:silver)', ['urn:mace:incommon:iap:silver']];
        yield 'an attribute of another voter' => ['OAUTH2_MAX_AGE(300)', null];
        yield 'nothing between the parentheses' => ['OAUTH2_ACR()', null];
        yield 'only spaces between the parentheses' => ['OAUTH2_ACR(   )', null];
        yield 'the closing parenthesis is missing' => ['OAUTH2_ACR(phr', null];
        yield 'a doubled closing parenthesis' => ['OAUTH2_ACR(phr))', ['phr)']];
        yield 'trailing characters' => ['OAUTH2_ACR(phr)x', null];
    }

    #[DataProvider('provideRequiredMaxAges')]
    public function testGetRequiredMaxAge(string $attribute, ?int $expected)
    {
        $this->assertSame($expected, OAuth2UserAuthenticationVoter::getRequiredMaxAge($attribute));
    }

    public static function provideRequiredMaxAges(): iterable
    {
        yield 'a number of seconds' => ['OAUTH2_MAX_AGE(300)', 300];
        yield 'no age allowed' => ['OAUTH2_MAX_AGE(0)', 0];
        yield 'spaces around the number' => ['OAUTH2_MAX_AGE( 300 )', 300];
        yield 'leading zeros' => ['OAUTH2_MAX_AGE(0300)', 300];
        yield 'an attribute of another voter' => ['OAUTH2_ACR(300)', null];
        yield 'nothing between the parentheses' => ['OAUTH2_MAX_AGE()', null];
        yield 'not a number' => ['OAUTH2_MAX_AGE(abc)', null];
        yield 'a negative number' => ['OAUTH2_MAX_AGE(-1)', null];
        yield 'a number with a fraction' => ['OAUTH2_MAX_AGE(1.5)', null];
        yield 'two numbers' => ['OAUTH2_MAX_AGE(300 600)', null];
        yield 'the closing parenthesis is missing' => ['OAUTH2_MAX_AGE(300', null];
        yield 'a doubled closing parenthesis' => ['OAUTH2_MAX_AGE(300))', null];
        yield 'trailing characters' => ['OAUTH2_MAX_AGE(300)x', null];
    }

    public function testSupportsAttribute()
    {
        $voter = self::createVoter();

        $this->assertTrue($voter->supportsAttribute('OAUTH2_ACR(phr)'));
        $this->assertTrue($voter->supportsAttribute('OAUTH2_MAX_AGE(300)'));
        $this->assertFalse($voter->supportsAttribute('OAUTH2_SCOPE(openid)'));
        $this->assertFalse($voter->supportsAttribute('ROLE_USER'));
        $this->assertTrue($voter->supportsType('string'));
    }

    private static function createVoter(): OAuth2UserAuthenticationVoter
    {
        return new OAuth2UserAuthenticationVoter(new MockClock('@'.self::NOW));
    }

    private static function createToken(array $attributes): TokenInterface
    {
        $token = new PostAuthenticationToken(new InMemoryUser('john', null), 'main', []);
        $token->setAttributes($attributes);

        return $token;
    }
}
