<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Strategy\UnanimousStrategy;
use Symfony\Component\Security\Core\Authorization\TraceableAccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\CallableVoter;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Tests\Fixtures\DummyVoter;
use Symfony\Component\Security\Core\User\InMemoryUser;

class TraceableAccessDecisionManagerTest extends TestCase
{
    #[DataProvider('provideObjectsAndLogs')]
    public function testDecideLog(array $expectedLog, array $attributes, $object, array $voterVotes, bool $result)
    {
        $token = new NullToken();
        $admMock = $this->createMock(AccessDecisionManagerInterface::class);

        $adm = new TraceableAccessDecisionManager($admMock);

        $admMock
            ->expects($this->once())
            ->method('decide')
            ->with($token, $attributes, $object)
            ->willReturnCallback(static function ($token, $attributes, $object) use ($voterVotes, $adm, $result) {
                foreach ($voterVotes as $voterVote) {
                    [$voter, $vote] = $voterVote;
                    $adm->addVoterVote($voter, $attributes, $vote);
                }

                return $result;
            })
        ;

        $adm->decide($token, $attributes, $object);

        $this->assertEquals($expectedLog, $adm->getDecisionLog());
    }

    public static function provideObjectsAndLogs(): \Generator
    {
        $voter1 = new DummyVoter();
        $voter2 = new DummyVoter();

        yield [
            [[
                'attributes' => ['ATTRIBUTE_1'],
                'object' => null,
                'depth' => 0,
                'result' => true,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['ATTRIBUTE_1'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => ['ATTRIBUTE_1'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
            ]],
            ['ATTRIBUTE_1'],
            null,
            [
                [$voter1, VoterInterface::ACCESS_GRANTED],
                [$voter2, VoterInterface::ACCESS_GRANTED],
            ],
            true,
        ];
        yield [
            [[
                'attributes' => ['ATTRIBUTE_1', 'ATTRIBUTE_2'],
                'object' => true,
                'depth' => 0,
                'result' => false,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['ATTRIBUTE_1', 'ATTRIBUTE_2'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => ['ATTRIBUTE_1', 'ATTRIBUTE_2'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
            ]],
            ['ATTRIBUTE_1', 'ATTRIBUTE_2'],
            true,
            [
                [$voter1, VoterInterface::ACCESS_ABSTAIN],
                [$voter2, VoterInterface::ACCESS_GRANTED],
            ],
            false,
        ];
        yield [
            [[
                'attributes' => [null],
                'object' => 'jolie string',
                'depth' => 0,
                'result' => false,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => [null], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => [null], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                ],
            ]],
            [null],
            'jolie string',
            [
                [$voter1, VoterInterface::ACCESS_ABSTAIN],
                [$voter2, VoterInterface::ACCESS_DENIED],
            ],
            false,
        ];
        yield [
            [[
                'attributes' => [12],
                'object' => 12345,
                'depth' => 0,
                'result' => true,
                'voterDetails' => [],
            ]],
            [12],
            12345,
            [],
            true,
        ];
        yield [
            [[
                'attributes' => [new \stdClass()],
                'object' => $x = fopen(__FILE__, 'r'),
                'depth' => 0,
                'result' => true,
                'voterDetails' => [],
            ]],
            [new \stdClass()],
            $x,
            [],
            true,
        ];
        yield [
            [[
                'attributes' => ['ATTRIBUTE_2'],
                'object' => $x = [],
                'depth' => 0,
                'result' => false,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['ATTRIBUTE_2'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => ['ATTRIBUTE_2'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                ],
            ]],
            ['ATTRIBUTE_2'],
            $x,
            [
                [$voter1, VoterInterface::ACCESS_ABSTAIN],
                [$voter2, VoterInterface::ACCESS_ABSTAIN],
            ],
            false,
        ];
        yield [
            [[
                'attributes' => [12.13],
                'object' => new \stdClass(),
                'depth' => 0,
                'result' => false,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => [12.13], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => [12.13], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                ],
            ]],
            [12.13],
            new \stdClass(),
            [
                [$voter1, VoterInterface::ACCESS_DENIED],
                [$voter2, VoterInterface::ACCESS_DENIED],
            ],
            false,
        ];
    }

    /**
     * Tests decision log returned when a voter call decide method of AccessDecisionManager.
     */
    public function testAccessDecisionManagerCalledByVoter()
    {
        $voter1 = $this->createStub(VoterInterface::class);

        $voter2 = $this->createStub(VoterInterface::class);

        $voter3 = $this->createStub(VoterInterface::class);

        $sut = new TraceableAccessDecisionManager(new AccessDecisionManager([$voter1, $voter2, $voter3]));

        $voter1
            ->method('vote')
            ->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut, $voter1) {
                $vote = \in_array('attr1', $attributes, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_ABSTAIN;
                $sut->addVoterVote($voter1, $attributes, $vote);

                return $vote;
            });

        $voter2
            ->method('vote')
            ->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut, $voter2) {
                if (\in_array('attr2', $attributes, true)) {
                    $vote = null == $subject ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
                } else {
                    $vote = VoterInterface::ACCESS_ABSTAIN;
                }

                $sut->addVoterVote($voter2, $attributes, $vote);

                return $vote;
            });

        $voter3
            ->method('vote')
            ->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut, $voter3) {
                if (\in_array('attr2', $attributes, true) && $subject) {
                    $vote = $sut->decide($token, $attributes) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
                } else {
                    $vote = VoterInterface::ACCESS_ABSTAIN;
                }

                $sut->addVoterVote($voter3, $attributes, $vote);

                return $vote;
            });

        $token = new NullToken();
        $sut->decide($token, ['attr1'], null);
        $sut->decide($token, ['attr2'], $obj = new \stdClass());

        $this->assertEquals([
            [
                'attributes' => ['attr1'],
                'object' => null,
                'depth' => 0,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['attr1'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
                'result' => true,
            ],
            [
                'attributes' => ['attr2'],
                'object' => $obj,
                'depth' => 0,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['attr2'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => ['attr2'], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                    ['voter' => $voter3, 'attributes' => ['attr2'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
                'result' => true,
            ],
            [
                'attributes' => ['attr2'],
                'object' => null,
                'depth' => 1,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['attr2'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                    ['voter' => $voter2, 'attributes' => ['attr2'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
                'result' => true,
            ],
        ], $sut->getDecisionLog());
    }

    public function testDecisionsAskedForByVotersAreLoggedUnderTheirDecision()
    {
        $voter = $this->createStub(VoterInterface::class);
        $sut = new TraceableAccessDecisionManager(new AccessDecisionManager([$voter]));

        $voter->method('vote')->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut) {
            switch ($attributes[0]) {
                case 'outer':
                    $sut->decide($token, ['middle']);
                    $sut->decide($token, ['sibling']);
                    break;
                case 'middle':
                    try {
                        $sut->decide($token, ['boom']);
                    } catch (\LogicException) {
                    }
                    $sut->decide($token, ['inner']);
                    break;
                case 'boom':
                    throw new \LogicException('boom');
            }

            return VoterInterface::ACCESS_GRANTED;
        });

        $sut->decide(new NullToken(), ['outer']);

        $this->assertSame([
            ['outer', 0, true],
            ['middle', 1, true],
            ['boom', 2, null],
            ['inner', 2, true],
            ['sibling', 1, true],
        ], array_map(static fn (array $log) => [$log['attributes'][0], $log['depth'], $log['result'] ?? null], $sut->getDecisionLog()));
    }

    public function testAFinishedAccessDecisionIsNotReused()
    {
        $sut = new TraceableAccessDecisionManager(new AccessDecisionManager([new RoleVoter()]));
        $token = new UsernamePasswordToken(new InMemoryUser('john', null, ['ROLE_USER']), 'main', ['ROLE_USER']);

        $this->assertTrue($sut->decide($token, ['ROLE_USER'], null, $accessDecision = new AccessDecision()));
        $this->assertFalse($sut->decide($token, ['ROLE_ADMIN']));

        $this->assertTrue($accessDecision->isGranted);
        $this->assertCount(1, $accessDecision->votes);
    }

    public function testGetVotersKeepsStringableVotersOfTheSameClassApart()
    {
        $isAuthor = new CallableVoter(static fn () => true, [], ['EDIT'], null, 'App\PostRules::isAuthor');
        $isLocked = new CallableVoter(static fn () => null, [], ['EDIT'], null, 'App\PostRules::isLocked');
        $voter = new DummyVoter();

        $decoratedAccessDecisionManager = $this->createStub(AccessDecisionManagerInterface::class);
        $accessDecisionManager = new TraceableAccessDecisionManager($decoratedAccessDecisionManager);
        $decoratedAccessDecisionManager->method('decide')->willReturnCallback(static function (TokenInterface $token, array $attributes) use ($accessDecisionManager, $isAuthor, $isLocked, $voter) {
            $accessDecisionManager->addVoterVote($isAuthor, $attributes, VoterInterface::ACCESS_GRANTED);
            $accessDecisionManager->addVoterVote($isLocked, $attributes, VoterInterface::ACCESS_ABSTAIN);
            $accessDecisionManager->addVoterVote($voter, $attributes, VoterInterface::ACCESS_ABSTAIN);

            return true;
        });

        $accessDecisionManager->decide(new NullToken(), ['EDIT']);
        $accessDecisionManager->decide(new NullToken(), ['EDIT']);

        $this->assertSame([$isAuthor, $isLocked, $voter], array_values($accessDecisionManager->getVoters()));
    }

    public function testCustomAccessDecisionManagerReturnsEmptyStrategy()
    {
        $admMock = $this->createStub(AccessDecisionManagerInterface::class);

        $adm = new TraceableAccessDecisionManager($admMock);

        $this->assertEquals('-', $adm->getStrategy());
    }

    public function testThrowsExceptionWhenMultipleAttributesNotAllowed()
    {
        $accessDecisionManager = new AccessDecisionManager();
        $traceableAccessDecisionManager = new TraceableAccessDecisionManager($accessDecisionManager);

        $this->expectException(InvalidArgumentException::class);
        $traceableAccessDecisionManager->decide(new NullToken(), ['attr1', 'attr2']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[DataProvider('allowMultipleAttributesProvider')]
    public function testAllowMultipleAttributes(array $attributes, bool $allowMultipleAttributes)
    {
        $accessDecisionManager = new AccessDecisionManager();
        $traceableAccessDecisionManager = new TraceableAccessDecisionManager($accessDecisionManager);

        $isGranted = $traceableAccessDecisionManager->decide(new NullToken(), $attributes, null, null, $allowMultipleAttributes);

        $this->assertFalse($isGranted);
    }

    public static function allowMultipleAttributesProvider(): \Generator
    {
        yield [
            ['attr1'],
            false,
        ];

        yield [
            ['attr1'],
            true,
        ];

        yield [
            ['attr1', 'attr2', 'attr3'],
            true,
        ];
    }

    public function testDecisionsAreNotLoggedWhileDisabled()
    {
        $disabled = true;
        $voter = $this->createStub(VoterInterface::class);
        $sut = new TraceableAccessDecisionManager(new AccessDecisionManager([$voter]), static function () use (&$disabled) { return $disabled; });
        $voter->method('vote')->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut, $voter) {
            $sut->addVoterVote($voter, $attributes, VoterInterface::ACCESS_GRANTED);

            return VoterInterface::ACCESS_GRANTED;
        });

        $token = new NullToken();

        $this->assertTrue($sut->decide($token, ['attr1'], new \stdClass(), $accessDecision = new AccessDecision()));
        $this->assertTrue($accessDecision->isGranted);
        $this->assertSame([], $sut->getDecisionLog());
        $this->assertSame([], $sut->getVoters());

        $disabled = false;
        $sut->decide($token, ['attr2']);

        $this->assertSame([['attr2']], array_column($sut->getDecisionLog(), 'attributes'));
        $this->assertCount(1, $sut->getDecisionLog()[0]['voterDetails']);
    }

    public function testResetClearsTheDecisionLog()
    {
        $voter = $this->createStub(VoterInterface::class);
        $sut = new TraceableAccessDecisionManager(new AccessDecisionManager([$voter]));
        $voter->method('vote')->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut, $voter) {
            $sut->addVoterVote($voter, $attributes, VoterInterface::ACCESS_GRANTED);

            return VoterInterface::ACCESS_GRANTED;
        });

        $token = new NullToken();
        $sut->decide($token, ['attr1']);
        $sut->reset();
        $sut->decide($token, ['attr2']);

        $this->assertSame([['attr2']], array_column($sut->getDecisionLog(), 'attributes'));
        $this->assertSame('affirmative', $sut->getStrategy());
        $this->assertContains($voter, $sut->getVoters());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testUnanimousStrategyLogsVotesForEachAttribute()
    {
        $voter = $this->createMock(VoterInterface::class);
        $sut = new TraceableAccessDecisionManager(new AccessDecisionManager([$voter], new UnanimousStrategy()));

        $roleVoter = new RoleVoter();
        $voter
            ->expects($this->exactly(2))
            ->method('vote')
            ->willReturnCallback(static function (TokenInterface $token, $subject, array $attributes) use ($sut, $voter, $roleVoter) {
                $vote = $roleVoter->vote($token, $subject, $attributes);
                $sut->addVoterVote($voter, $attributes, $vote);

                return $vote;
            });

        $token = $this->createStub(TokenInterface::class);
        $token->method('getRoleNames')->willReturn(['ROLE_ADMIN']);

        $this->assertFalse($sut->decide($token, ['ROLE_ADMIN', 'ROLE_AUDITOR'], null, true));

        $this->assertEquals([
            [
                'attributes' => ['ROLE_ADMIN', 'ROLE_AUDITOR'],
                'object' => null,
                'depth' => 0,
                'voterDetails' => [
                    ['voter' => $voter, 'attributes' => ['ROLE_ADMIN'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                    ['voter' => $voter, 'attributes' => ['ROLE_AUDITOR'], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                ],
                'result' => false,
            ],
        ], $sut->getDecisionLog());
    }
}
