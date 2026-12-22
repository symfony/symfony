<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Authorization\Voter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Strategy\AccessDecisionStrategyInterface;
use Symfony\Component\Security\Core\Authorization\Strategy\AffirmativeStrategy;
use Symfony\Component\Security\Core\Authorization\Strategy\ConsensusStrategy;
use Symfony\Component\Security\Core\Authorization\Strategy\PriorityStrategy;
use Symfony\Component\Security\Core\Authorization\Strategy\UnanimousStrategy;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class VoterTest extends TestCase
{
    protected TokenInterface $token;

    protected function setUp(): void
    {
        $this->token = new NullToken();
    }

    public static function getTests(): array
    {
        $voter = new VoterTest_Voter();
        $integerVoter = new IntegerVoterTest_Voter();
        $abstainingVoter = new AbstainingVoterTest_Voter();
        $grantingVoter = new GrantingVoterTest_Voter();

        return [
            [$voter, ['EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if attribute and class are supported and attribute grants access'],
            [$voter, ['EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if attribute and class are supported and attribute grants access', new Vote()],
            [$voter, ['CREATE'], VoterInterface::ACCESS_DENIED, new \stdClass(), 'ACCESS_DENIED if attribute and class are supported and attribute does not grant access'],
            [$voter, ['CREATE'], VoterInterface::ACCESS_DENIED, new \stdClass(), 'ACCESS_DENIED if attribute and class are supported and attribute does not grant access', new Vote()],

            [$voter, ['DELETE', 'EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if one attribute is supported and grants access'],
            [$voter, ['DELETE', 'EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if one attribute is supported and grants access', new Vote()],
            [$voter, ['DELETE', 'CREATE'], VoterInterface::ACCESS_DENIED, new \stdClass(), 'ACCESS_DENIED if one attribute is supported and denies access'],
            [$voter, ['DELETE', 'CREATE'], VoterInterface::ACCESS_DENIED, new \stdClass(), 'ACCESS_DENIED if one attribute is supported and denies access', new Vote()],

            [$voter, ['CREATE', 'EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if one attribute grants access'],
            [$voter, ['CREATE', 'EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if one attribute grants access', new Vote()],

            [$voter, ['DELETE'], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if no attribute is supported'],
            [$voter, ['DELETE'], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if no attribute is supported', new Vote()],

            [$voter, ['EDIT'], VoterInterface::ACCESS_ABSTAIN, new class {}, 'ACCESS_ABSTAIN if class is not supported'],
            [$voter, ['EDIT'], VoterInterface::ACCESS_ABSTAIN, new class {}, 'ACCESS_ABSTAIN if class is not supported', new Vote()],

            [$voter, ['EDIT'], VoterInterface::ACCESS_ABSTAIN, null, 'ACCESS_ABSTAIN if object is null'],
            [$voter, ['EDIT'], VoterInterface::ACCESS_ABSTAIN, null, 'ACCESS_ABSTAIN if object is null', new Vote()],

            [$voter, [], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if no attributes were provided'],
            [$voter, [], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if no attributes were provided', new Vote()],

            [$voter, [new StringableAttribute()], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if attribute and class are supported and attribute grants access'],
            [$voter, [new StringableAttribute()], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if attribute and class are supported and attribute grants access', new Vote()],

            [$voter, [new \stdClass()], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if attributes were not strings'],
            [$voter, [new \stdClass()], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if attributes were not strings', new Vote()],

            [$integerVoter, [42], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if attribute is an integer'],
            [$integerVoter, [42], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if attribute is an integer', new Vote()],

            [$abstainingVoter, ['VIEW'], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if the attribute is supported and its rule returns null'],
            [$abstainingVoter, ['VIEW'], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if the attribute is supported and its rule returns null', new Vote()],
            [$abstainingVoter, ['VIEW', 'CREATE'], VoterInterface::ACCESS_DENIED, new \stdClass(), 'ACCESS_DENIED if one attribute abstains and another one denies access'],
            [$abstainingVoter, ['CREATE', 'VIEW'], VoterInterface::ACCESS_DENIED, new \stdClass(), 'ACCESS_DENIED if one attribute denies access and another one abstains', new Vote()],
            [$abstainingVoter, ['VIEW', 'EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if one attribute abstains and another one grants access', new Vote()],

            [$grantingVoter, ['EDIT'], VoterInterface::ACCESS_GRANTED, new \stdClass(), 'ACCESS_GRANTED if a rule narrowed to ?true grants access', new Vote()],
            [$grantingVoter, ['VIEW'], VoterInterface::ACCESS_ABSTAIN, new \stdClass(), 'ACCESS_ABSTAIN if a rule narrowed to ?true does not apply', new Vote()],
        ];
    }

    #[DataProvider('getTests')]
    public function testVote(VoterInterface $voter, array $attributes, $expectedVote, $object, $message, ?Vote $vote = null)
    {
        $this->assertSame($expectedVote, $voter->vote($this->token, $object, $attributes, $vote), $message);

        if (null !== $vote) {
            self::assertSame($expectedVote, $vote->result);
        }
    }

    public static function provideStrategies(): iterable
    {
        yield 'affirmative' => [new AffirmativeStrategy()];
        yield 'consensus' => [new ConsensusStrategy()];
        yield 'unanimous' => [new UnanimousStrategy()];
        yield 'priority' => [new PriorityStrategy()];
    }

    #[DataProvider('provideStrategies')]
    public function testAbstainingFromTheRuleLeavesTheDecisionToTheOtherVoters(AccessDecisionStrategyInterface $strategy)
    {
        $grantingVoter = new class implements VoterInterface {
            public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
            {
                return self::ACCESS_GRANTED;
            }
        };

        $accessDecisionManager = new AccessDecisionManager([new AbstainingVoterTest_Voter(), $grantingVoter], $strategy);

        $this->assertTrue($accessDecisionManager->decide($this->token, ['VIEW'], new \stdClass()));
    }

    public function testVoteWithTypeError()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Should error');
        (new TypeErrorVoterTest_Voter())->vote($this->token, new \stdClass(), ['EDIT']);
    }

    public function testVoteWithNonStringAttributeOnAnonymousVoter()
    {
        $voter = new class extends VoterTest_Voter {
            protected function supports(string $attribute, $object): bool
            {
                return true;
            }
        };

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($this->token, new \stdClass(), [new \stdClass()]));
    }

    public function testVoteWithTypeErrorFromNestedSupportsCall()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('VoterTest_Voter::supports(): Argument #1 ($attribute) must be of type string, stdClass given');

        (new NestedTypeErrorVoterTest_Voter())->vote($this->token, new \stdClass(), ['EDIT']);
    }

    public function testVoteWithTypeErrorFromNestedVote()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('VoterTest_Voter::voteOnAttribute(): Argument #1 ($attribute) must be of type string, stdClass given');

        (new NestedVoteVoterTest_Voter())->vote($this->token, new \stdClass(), ['EDIT']);
    }
}

class VoterTest_Voter extends Voter
{
    protected function voteOnAttribute(string $attribute, $object, TokenInterface $token, ?Vote $vote = null): bool
    {
        return 'EDIT' === $attribute;
    }

    protected function supports(string $attribute, $object): bool
    {
        return $object instanceof \stdClass && \in_array($attribute, ['EDIT', 'CREATE'], true);
    }
}

class AbstainingVoterTest_Voter extends Voter
{
    protected function voteOnAttribute(string $attribute, $object, TokenInterface $token, ?Vote $vote = null): ?bool
    {
        return match ($attribute) {
            'EDIT' => true,
            'CREATE' => false,
            default => null,
        };
    }

    protected function supports(string $attribute, $object): bool
    {
        return $object instanceof \stdClass && \in_array($attribute, ['EDIT', 'CREATE', 'VIEW'], true);
    }
}

class GrantingVoterTest_Voter extends Voter
{
    protected function voteOnAttribute(string $attribute, $object, TokenInterface $token, ?Vote $vote = null): ?true
    {
        return 'EDIT' === $attribute ?: null;
    }

    protected function supports(string $attribute, $object): bool
    {
        return $object instanceof \stdClass && \in_array($attribute, ['EDIT', 'VIEW'], true);
    }
}

class IntegerVoterTest_Voter extends Voter
{
    protected function voteOnAttribute($attribute, $object, TokenInterface $token, ?Vote $vote = null): bool
    {
        return 42 === $attribute;
    }

    protected function supports($attribute, $object): bool
    {
        return $object instanceof \stdClass && \is_int($attribute);
    }
}

class TypeErrorVoterTest_Voter extends Voter
{
    protected function voteOnAttribute($attribute, $object, TokenInterface $token, ?Vote $vote = null): bool
    {
        return false;
    }

    protected function supports($attribute, $object): bool
    {
        throw new \TypeError('Should error');
    }
}

class StringableAttribute
{
    public function __toString(): string
    {
        return 'EDIT';
    }
}

class NestedTypeErrorVoterTest_Voter extends VoterTest_Voter
{
    protected function supports(string $attribute, $object): bool
    {
        return parent::supports($object, $attribute);
    }
}

class NestedVoteVoterTest_Voter extends VoterTest_Voter
{
    protected function supports(string $attribute, $object): bool
    {
        return VoterInterface::ACCESS_GRANTED === (new WidenedSupportsVoterTest_Voter())->vote(new NullToken(), $object, [new \stdClass()]);
    }
}

class WidenedSupportsVoterTest_Voter extends VoterTest_Voter
{
    protected function supports($attribute, $object): bool
    {
        return true;
    }
}
