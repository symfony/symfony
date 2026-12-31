<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\EmailVerification;

use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\EmailVerification\Exception\ExpiredEmailVerificationTokenException;
use Symfony\Component\Security\Core\EmailVerification\Exception\InvalidEmailVerificationTokenException;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Link\LinkToken;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Creates tokens made of a signature and an expiry time, so that nothing has to be stored.
 *
 * The signature covers the identifier and the password of the user, the address to verify and the expiry time.
 * None of them can be found from the token without the secret, except the expiry time.
 */
final class EmailVerificationTokenManager implements EmailVerificationTokenManagerInterface
{
    private string $key;

    /**
     * @param int $lifetime The number of seconds the tokens are valid for
     */
    public function __construct(
        #[\SensitiveParameter] string $secret,
        private int $lifetime = 3600,
        private ?ClockInterface $clock = null,
    ) {
        if ('' === $secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        // what is signed with the same secret for another purpose must not be a valid token
        $this->key = hash_hmac('sha256', 'email_verification', $secret, true);
    }

    public function createToken(UserInterface $user, string $email, ?int $lifetime = null): LinkToken
    {
        $expiresAt = $this->now() + ($lifetime ?? $this->lifetime);

        return new LinkToken($this->sign($user, $email, (string) $expiresAt).$expiresAt, \DateTimeImmutable::createFromTimestamp($expiresAt));
    }

    public function validateToken(#[\SensitiveParameter] string $token, UserInterface $user, ?string $email): void
    {
        if (null === $email || !preg_match('/^([A-Za-z0-9_-]{43})(\d++)$/D', $token, $parts) || !hash_equals($this->sign($user, $email, $parts[2]), $parts[1])) {
            throw new InvalidEmailVerificationTokenException('The email verification token is not valid for this user and this email address.');
        }

        if ((int) $parts[2] < $this->now()) {
            throw new ExpiredEmailVerificationTokenException('The email verification token has expired.');
        }
    }

    private function sign(UserInterface $user, string $email, string $expiresAt): string
    {
        $password = $user instanceof PasswordAuthenticatedUserInterface ? $user->getPassword() : null;
        $signature = hash_hmac('sha256', serialize([$user->getUserIdentifier(), $password, $email, $expiresAt]), $this->key, true);

        return strtr(rtrim(base64_encode($signature), '='), '+/', '-_');
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }
}
