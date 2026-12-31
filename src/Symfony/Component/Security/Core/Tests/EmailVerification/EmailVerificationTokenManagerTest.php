<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\EmailVerification;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\EmailVerification\EmailVerificationTokenManager;
use Symfony\Component\Security\Core\EmailVerification\Exception\ExpiredEmailVerificationTokenException;
use Symfony\Component\Security\Core\EmailVerification\Exception\InvalidEmailVerificationTokenException;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

class EmailVerificationTokenManagerTest extends TestCase
{
    private const NOW = 1798804800;

    private MockClock $clock;
    private EmailVerificationTokenManager $tokenManager;

    protected function setUp(): void
    {
        $this->clock = new MockClock('@'.self::NOW);
        $this->tokenManager = new EmailVerificationTokenManager('s3cret', 3600, $this->clock);
    }

    public function testATokenIsValidUntilItExpires()
    {
        $user = new InMemoryUser('jane', 'password-hash');
        $token = $this->tokenManager->createToken($user, 'jane@example.com');
        $this->assertSame(self::NOW + 3600, $token->getExpiresAt()->getTimestamp());

        $this->tokenManager->validateToken($token->getToken(), $user, 'jane@example.com');
        $this->clock->sleep(3600);
        $this->tokenManager->validateToken($token->getToken(), $user, 'jane@example.com');
        $this->clock->sleep(1);

        try {
            $this->tokenManager->validateToken($token->getToken(), $user, 'jane@example.com');
            $this->fail('The token should have expired.');
        } catch (ExpiredEmailVerificationTokenException $e) {
            $this->assertSame('Email verification link has expired.', $e->getMessageKey());
        }
    }

    public function testATokenCanHaveItsOwnLifetime()
    {
        $user = new InMemoryUser('jane', 'password-hash');
        $token = $this->tokenManager->createToken($user, 'jane@example.com', 864000);
        $this->assertSame(self::NOW + 864000, $token->getExpiresAt()->getTimestamp());

        $this->clock->sleep(864000);
        $this->tokenManager->validateToken($token->getToken(), $user, 'jane@example.com');
        $this->clock->sleep(1);

        $this->expectException(ExpiredEmailVerificationTokenException::class);
        $this->tokenManager->validateToken($token->getToken(), $user, 'jane@example.com');
    }

    #[DataProvider('provideOtherUsersAndEmails')]
    public function testATokenIsOnlyValidForTheSameUserAndTheSameEmail(UserInterface $user, ?string $email)
    {
        $token = $this->tokenManager->createToken(new InMemoryUser('jane', 'password-hash'), 'jane@example.com')->getToken();

        try {
            $this->tokenManager->validateToken($token, $user, $email);
            $this->fail('The token should not be valid.');
        } catch (InvalidEmailVerificationTokenException $e) {
            $this->assertNotInstanceOf(ExpiredEmailVerificationTokenException::class, $e);
            $this->assertSame('Invalid email verification link.', $e->getMessageKey());
        }
    }

    public static function provideOtherUsersAndEmails(): iterable
    {
        yield 'another email' => [new InMemoryUser('jane', 'password-hash'), 'victim@example.com'];
        yield 'no email' => [new InMemoryUser('jane', 'password-hash'), null];
        yield 'another user with the same email' => [new InMemoryUser('john', 'password-hash'), 'jane@example.com'];
        yield 'the password changed' => [new InMemoryUser('jane', 'another-hash'), 'jane@example.com'];
        yield 'the password was removed' => [new InMemoryUser('jane', null), 'jane@example.com'];
        yield 'the same characters, split in another way' => [new InMemoryUser('janepass', 'word-hash'), 'jane@example.com'];
    }

    public function testUsersWithoutPassword()
    {
        $user = $this->createStub(UserInterface::class);
        $user->method('getUserIdentifier')->willReturn('jane');
        $token = $this->tokenManager->createToken($user, 'jane@example.com')->getToken();

        $this->tokenManager->validateToken($token, $user, 'jane@example.com');

        $this->expectException(InvalidEmailVerificationTokenException::class);
        $this->tokenManager->validateToken($token, $user, 'victim@example.com');
    }

    #[DataProvider('provideInvalidTokens')]
    public function testInvalidTokens(string $token)
    {
        $this->expectExceptionObject(new InvalidEmailVerificationTokenException('The email verification token is not valid for this user and this email address.'));

        $this->tokenManager->validateToken($token, new InMemoryUser('jane', 'password-hash'), 'jane@example.com');
    }

    public static function provideInvalidTokens(): iterable
    {
        $token = (new EmailVerificationTokenManager('s3cret', 3600, new MockClock('@'.self::NOW)))->createToken(new InMemoryUser('jane', 'password-hash'), 'jane@example.com')->getToken();
        $signature = substr($token, 0, 43);

        yield 'empty' => [''];
        yield 'signature only' => [$signature];
        yield 'expiry time only' => [(string) (self::NOW + 3600)];
        yield 'later expiry time' => [$signature.(self::NOW + 7200)];
        yield 'past expiry time' => [$signature.(self::NOW - 1)];
        yield 'expiry time that does not fit in an integer' => [$signature.str_repeat('9', 40)];
        yield 'negative expiry time' => [$signature.'-'.(self::NOW + 3600)];
        yield 'another signature' => [str_repeat('A', 43).(self::NOW + 3600)];
        yield 'new line at the end' => [$token."\n"];
        yield 'extra characters' => [$token.'x'];
        yield 'another secret' => [(new EmailVerificationTokenManager('0ther', 3600, new MockClock('@'.self::NOW)))->createToken(new InMemoryUser('jane', 'password-hash'), 'jane@example.com')->getToken()];
        yield 'signed with the secret itself' => [strtr(rtrim(base64_encode(hash_hmac('sha256', serialize(['jane', 'password-hash', 'jane@example.com', (string) (self::NOW + 3600)]), 's3cret', true)), '='), '+/', '-_').(self::NOW + 3600)];
    }

    public function testATokenOnlyContainsASignatureAndTheExpiryTime()
    {
        $token = $this->tokenManager->createToken(new InMemoryUser('jane', 'password-hash'), 'jane@example.com')->getToken();

        $this->assertMatchesRegularExpression('/^[\w-]{43}'.(self::NOW + 3600).'$/', $token);
    }

    public function testTheSecretCannotBeEmpty()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        new EmailVerificationTokenManager('');
    }
}
