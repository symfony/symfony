<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\ResetPassword;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\ResetPassword\Exception\ExpiredResetPasswordTokenException;
use Symfony\Component\Security\Core\ResetPassword\Exception\InvalidResetPasswordTokenException;
use Symfony\Component\Security\Core\ResetPassword\Exception\TooManyResetPasswordRequestsException;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequest;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordTokenManager;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Core\Tests\Fixtures\InMemoryResetPasswordRequestStorage;
use Symfony\Component\Security\Core\Tests\Fixtures\ResetPasswordUser;
use Symfony\Component\Security\Core\Tests\Fixtures\ResetPasswordUserProvider;
use Symfony\Component\Security\Core\User\InMemoryUser;

class ResetPasswordTokenManagerTest extends TestCase
{
    private MockClock $clock;
    private ResetPasswordUser $jane;
    private ResetPasswordUserProvider $userProvider;
    private InMemoryResetPasswordRequestStorage $storage;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2027-01-01 12:00:00 UTC');
        $this->jane = new ResetPasswordUser('jane', 'old-hash', 'jane@example.com');
        $this->userProvider = new ResetPasswordUserProvider($this->jane, new ResetPasswordUser('john', 'john-hash', 'john@example.com'));
        $this->storage = new InMemoryResetPasswordRequestStorage();
    }

    public function testTheTokenGivesTheUserItWasCreatedFor()
    {
        $manager = $this->createManager();

        $token = $manager->createToken($this->jane);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $token->getToken());
        $this->assertSame('2027-01-01T13:00:00+00:00', $token->getExpiresAt()->format('c'));
        $this->assertSame($this->jane, $manager->validateToken($token->getToken()));
    }

    public function testValidatingATokenDoesNotInvalidateIt()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $manager->validateToken($token);

        $this->assertSame($this->jane, $manager->validateToken($token));
    }

    public function testTheStorageGetsNoSecret()
    {
        $token = $this->createManager()->createToken($this->jane)->getToken();

        $this->assertCount(1, $this->storage->requests);
        $request = current($this->storage->requests);
        $this->assertSame(substr($token, 0, 32), $request->selector);
        $this->assertSame('jane', $request->userIdentifier);
        $this->assertSame($this->clock->now()->getTimestamp(), $request->requestedAt);
        $this->assertSame($this->clock->now()->getTimestamp() + 3600, $request->expiresAt);
        $this->assertStringNotContainsString(substr($token, 32), serialize($request));
    }

    #[DataProvider('provideMalformedTokens')]
    public function testMalformedTokensAreRejectedBeforeTheStorageIsRead(string $token)
    {
        $this->storage = $this->createMock(InMemoryResetPasswordRequestStorage::class);
        $this->storage->expects($this->never())->method('find');

        $this->expectException(InvalidResetPasswordTokenException::class);

        $this->createManager()->validateToken($token);
    }

    public static function provideMalformedTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'only a selector' => [str_repeat('a', 32)];
        yield 'one character short' => [str_repeat('a', 63)];
        yield 'one character long' => [str_repeat('a', 65)];
        yield 'uppercase' => [str_repeat('A', 64)];
        yield 'not hexadecimal' => [str_repeat('z', 64)];
        yield 'trailing new line' => [str_repeat('a', 64)."\n"];
        yield 'multibyte' => [str_repeat('é', 32)];
    }

    public function testAnUnknownTokenIsRejected()
    {
        $manager = $this->createManager();
        $manager->createToken($this->jane);

        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken(str_repeat('a', 64));
    }

    public function testTheSecretPartOfTheTokenIsVerifiedBeforeTheUserIsLoaded()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        try {
            $manager->validateToken(substr($token, 0, 32).str_repeat('a', 32));
            $this->fail('The token must be rejected.');
        } catch (InvalidResetPasswordTokenException) {
        }

        $this->assertSame(0, $this->userProvider->loadCount);
    }

    public function testATokenIsValidUntilItExpires()
    {
        $manager = $this->createManager(600);
        $token = $manager->createToken($this->jane)->getToken();

        $this->clock->sleep(600);
        $this->assertSame($this->jane, $manager->validateToken($token));

        $this->clock->sleep(1);
        $this->expectException(ExpiredResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testTheMessageForTheUserTellsExpiredTokensFromUsedOnes()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $this->clock->sleep(3601);

        try {
            $manager->validateToken($token);
            $this->fail('The token must be rejected.');
        } catch (InvalidResetPasswordTokenException $e) {
            $this->assertSame('Password reset link has expired.', $e->getMessageKey());
        }

        $manager->removeTokens($this->jane);

        try {
            $manager->validateToken($token);
            $this->fail('The token must be rejected.');
        } catch (InvalidResetPasswordTokenException $e) {
            $this->assertSame('Invalid or already used password reset link.', $e->getMessageKey());
        }
    }

    public function testTheLifetimeCanBeSetPerToken()
    {
        $manager = $this->createManager(600);
        $token = $manager->createToken($this->jane, 7 * 86400);

        $this->assertSame('2027-01-08T12:00:00+00:00', $token->getExpiresAt()->format('c'));

        $this->clock->sleep(6 * 86400);

        $this->assertSame($this->jane, $manager->validateToken($token->getToken()));
    }

    public function testChangingThePasswordInvalidatesTheToken()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $this->jane->password = 'new-hash';

        try {
            $manager->validateToken($token);
            $this->fail('The token must be rejected.');
        } catch (InvalidResetPasswordTokenException $e) {
            $this->assertNotInstanceOf(ExpiredResetPasswordTokenException::class, $e);
        }
    }

    public function testATokenCreatedForAUserWithoutPasswordIsInvalidOnceThePasswordIsSet()
    {
        $this->jane->password = null;
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $this->assertSame($this->jane, $manager->validateToken($token));

        $this->jane->password = 'new-hash';
        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testChangingAnotherSignaturePropertyInvalidatesTheTokens()
    {
        $manager = $this->createManager(3600, 3600, ['password', 'email']);
        $token = $manager->createToken($this->jane)->getToken();

        $this->jane->email = 'jane@example.org';
        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testATokenIsNotAcceptedForAnotherUserWhoTakesTheSameIdentifier()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $this->userProvider->users = [new ResetPasswordUser('jane', 'hash-of-someone-else')];
        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testATokenIsRejectedWhenItsUserDoesNotExistAnymore()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $this->userProvider->users = [];
        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testATokenCannotBeMovedToAnotherUserInTheStorage()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $request = current($this->storage->requests);
        $this->storage->requests[$request->selector] = new ResetPasswordRequest($request->selector, 'john', $request->hash, $request->requestedAt, $request->expiresAt);
        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testTheLifeOfATokenCannotBeExtendedInTheStorage()
    {
        $manager = $this->createManager();
        $token = $manager->createToken($this->jane)->getToken();

        $request = current($this->storage->requests);
        $this->storage->requests[$request->selector] = new ResetPasswordRequest($request->selector, $request->userIdentifier, $request->hash, $request->requestedAt, $request->expiresAt + 1);
        $this->expectException(InvalidResetPasswordTokenException::class);

        $manager->validateToken($token);
    }

    public function testAUserCannotAskForTokensTooOften()
    {
        $manager = $this->createManager(3600, 900);
        $token = $manager->createToken($this->jane)->getToken();

        $this->clock->sleep(899);

        try {
            $manager->createToken($this->jane);
            $this->fail('The second token must be refused.');
        } catch (TooManyResetPasswordRequestsException $e) {
            $this->assertSame('2027-01-01T12:15:00+00:00', $e->getRetryAfter()->format('c'));
            $this->assertSame('A password reset link has already been requested, please check your email or try again later.', $e->getMessageKey());
        }

        $this->assertSame($this->jane, $manager->validateToken($token));

        $this->clock->sleep(1);

        $this->assertNotSame($token, $manager->createToken($this->jane)->getToken());
    }

    #[TestWith([0])]
    #[TestWith([60])]
    public function testThePreviousTokensOfAUserStayValidUntilThePasswordChanges(int $throttleLimit)
    {
        $manager = $this->createManager(3600, $throttleLimit);
        $tokens = [];
        for ($i = 0; $i < 3; ++$i) {
            $tokens[] = $manager->createToken($this->jane)->getToken();
            $this->clock->sleep($throttleLimit);
        }

        foreach ($tokens as $token) {
            $this->assertSame($this->jane, $manager->validateToken($token));
        }

        $this->jane->password = 'new-hash';

        foreach ($tokens as $token) {
            try {
                $manager->validateToken($token);
                $this->fail('The token must be rejected.');
            } catch (InvalidResetPasswordTokenException $e) {
                $this->assertNotInstanceOf(ExpiredResetPasswordTokenException::class, $e);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testParallelRequestsOfAUserOnlyGetOneToken(bool $hasPreviousToken)
    {
        $manager = $this->createManager(3600, 900);

        if ($hasPreviousToken) {
            $manager->createToken($this->jane);
            $this->clock->sleep(900);
        }

        $token = null;
        $this->storage->parallelRequest = function () use ($manager, &$token) { $token = $manager->createToken($this->jane)->getToken(); };

        try {
            $manager->createToken($this->jane);
            $this->fail('The second token must be refused.');
        } catch (TooManyResetPasswordRequestsException $e) {
            $this->assertSame($this->clock->now()->getTimestamp() + 900, $e->getRetryAfter()->getTimestamp());
        }

        $this->assertCount($hasPreviousToken ? 2 : 1, $this->storage->requests);
        $this->assertSame($this->jane, $manager->validateToken($token));
    }

    public function testParallelRequestsOfAUserAllGetATokenWithoutThrottling()
    {
        $manager = $this->createManager(3600, 0);
        $parallelToken = null;
        $this->storage->parallelRequest = function () use ($manager, &$parallelToken) { $parallelToken = $manager->createToken($this->jane)->getToken(); };

        $token = $manager->createToken($this->jane)->getToken();

        $this->assertNotSame($token, $parallelToken);
        $this->assertSame($this->jane, $manager->validateToken($token));
        $this->assertSame($this->jane, $manager->validateToken($parallelToken));
    }

    public function testTheSelectorCannotBeComputedWithoutTheSecret()
    {
        $token = $this->createManager()->createToken($this->jane)->getToken();
        $this->storage->requests = [];
        $otherToken = $this->createManager(3600, 3600, ['password'], 'other-s3cret')->createToken($this->jane)->getToken();

        $this->assertNotSame(substr($token, 0, 32), substr($otherToken, 0, 32));
    }

    public function testATokenStaysValidWhenTheSecretIsRotated()
    {
        $token = $this->createManager(3600, 3600, ['password'], 'old')->createToken($this->jane)->getToken();

        $this->assertSame($this->jane, $this->createManager(3600, 3600, ['password'], ['new', 'old'])->validateToken($token));

        $this->expectException(InvalidResetPasswordTokenException::class);

        $this->createManager(3600, 3600, ['password'], 'new')->validateToken($token);
    }

    public function testThrottlingIsPerUser()
    {
        $manager = $this->createManager();
        $manager->createToken($this->jane);

        $john = $this->userProvider->loadUserByIdentifier('john');

        $this->assertSame($john, $manager->validateToken($manager->createToken($john)->getToken()));
    }

    public function testAUserIsNotThrottledOnceThePreviousTokenHasExpired()
    {
        $manager = $this->createManager(600, 3600);
        $manager->createToken($this->jane);

        try {
            $manager->createToken($this->jane);
            $this->fail('The second token must be refused.');
        } catch (TooManyResetPasswordRequestsException $e) {
            $this->assertSame('2027-01-01T12:10:01+00:00', $e->getRetryAfter()->format('c'));
        }

        $this->clock->sleep(601);

        $this->assertSame($this->jane, $manager->validateToken($manager->createToken($this->jane)->getToken()));
    }

    public function testRemovingTheTokensOfAUser()
    {
        $manager = $this->createManager(3600, 900);
        $tokens = [$manager->createToken($this->jane)->getToken()];
        $this->clock->sleep(900);
        $tokens[] = $manager->createToken($this->jane)->getToken();
        $johnToken = $manager->createToken($john = $this->userProvider->loadUserByIdentifier('john'))->getToken();

        $manager->removeTokens($this->jane);

        $this->assertSame($john, $manager->validateToken($johnToken));
        $this->assertSame($this->jane, $manager->validateToken($manager->createToken($this->jane)->getToken()));

        foreach ($tokens as $token) {
            try {
                $manager->validateToken($token);
                $this->fail('The token must be rejected.');
            } catch (InvalidResetPasswordTokenException $e) {
                $this->assertNotInstanceOf(ExpiredResetPasswordTokenException::class, $e);
            }
        }
    }

    public function testCreatingATokenForAUserOfAnotherProviderFails()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Cannot create a reset password token for a "%s": the user provider "%s" does not support this class.', InMemoryUser::class, ResetPasswordUserProvider::class));

        $this->createManager()->createToken(new InMemoryUser('jane', 'old-hash'));
    }

    private function createManager(int $lifetime = 3600, int $throttleLimit = 3600, array $signatureProperties = ['password'], string|array $secret = 's3cret'): ResetPasswordTokenManager
    {
        $signatureHasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), $signatureProperties, $secret, null, null, $this->clock, 'reset_password');

        return new ResetPasswordTokenManager($this->userProvider, $this->storage, $signatureHasher, $lifetime, $throttleLimit, $this->clock);
    }
}
