<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\ResetPassword;

use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\Link\LinkToken;
use Symfony\Component\Security\Core\ResetPassword\Exception\ExpiredResetPasswordTokenException;
use Symfony\Component\Security\Core\ResetPassword\Exception\InvalidResetPasswordTokenException;
use Symfony\Component\Security\Core\ResetPassword\Exception\TooManyResetPasswordRequestsException;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Creates tokens made of two parts: a selector that identifies the stored request, and a verifier that only the user knows.
 *
 * The storage gets a signature that covers the verifier, the user identifier, the expiry time and the signature properties of the user.
 * Reading the storage is then not enough to find a token, and writing to it is not enough to forge one.
 */
final class ResetPasswordTokenManager implements ResetPasswordTokenManagerInterface
{
    /**
     * @param SignatureHasher $signatureHasher Its signature properties should include the password, so that changing it invalidates the tokens
     * @param int             $lifetime        The number of seconds the tokens are valid for
     * @param int             $throttleLimit   The number of seconds a user has to wait before asking for another token, unless the previous one has expired
     */
    public function __construct(
        private UserProviderInterface $userProvider,
        private ResetPasswordRequestStorageInterface $storage,
        private SignatureHasher $signatureHasher,
        private int $lifetime = 3600,
        private int $throttleLimit = 60,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function createToken(UserInterface $user, ?int $lifetime = null): LinkToken
    {
        if (!$this->userProvider->supportsClass($user::class)) {
            throw new InvalidArgumentException(\sprintf('Cannot create a reset password token for a "%s": the user provider "%s" does not support this class.', get_debug_type($user), get_debug_type($this->userProvider)));
        }

        $now = $this->clock?->now()->getTimestamp() ?? time();
        $latestRequest = $this->storage->findLatest($user->getUserIdentifier());

        if ($latestRequest && $now < $this->getRetryAfter($latestRequest)) {
            throw new TooManyResetPasswordRequestsException(\DateTimeImmutable::createFromTimestamp($this->getRetryAfter($latestRequest)));
        }

        $verifier = bin2hex(random_bytes(16));
        $expiresAt = $now + ($lifetime ?? $this->lifetime);
        $hash = $this->signatureHasher->computeSignatureHash($user, $expiresAt, ['verifier' => $verifier]);
        $request = new ResetPasswordRequest($this->createSelector($user, $latestRequest), $user->getUserIdentifier(), $hash, $now, $expiresAt);

        if (!$this->storage->save($request)) {
            throw new TooManyResetPasswordRequestsException(\DateTimeImmutable::createFromTimestamp($this->getRetryAfter($request)));
        }

        return new LinkToken($request->selector.$verifier, \DateTimeImmutable::createFromTimestamp($expiresAt));
    }

    public function validateToken(#[\SensitiveParameter] string $token): UserInterface
    {
        if (!preg_match('/^([0-9a-f]{32})([0-9a-f]{32})$/D', $token, $parts)) {
            throw new InvalidResetPasswordTokenException('The reset password token is malformed.');
        }

        if (!$request = $this->storage->find($parts[1])) {
            throw new InvalidResetPasswordTokenException('The reset password token does not exist.');
        }

        $parameters = ['verifier' => $parts[2]];

        try {
            $this->signatureHasher->acceptSignatureHash($request->userIdentifier, $request->expiresAt, $request->hash, $parameters);

            $user = $this->userProvider->loadUserByIdentifier($request->userIdentifier);

            $this->signatureHasher->verifySignatureHash($user, $request->expiresAt, $request->hash, $parameters);
        } catch (ExpiredSignatureException $e) {
            throw new ExpiredResetPasswordTokenException('The reset password token has expired.', 0, $e);
        } catch (InvalidSignatureException|UserNotFoundException $e) {
            throw new InvalidResetPasswordTokenException('The reset password token is not valid.', 0, $e);
        }

        return $user;
    }

    public function removeTokens(UserInterface $user): void
    {
        $this->storage->removeAll($user->getUserIdentifier());
    }

    /**
     * Gives the same selector to the calls that find the same latest request, so that the storage only accepts one of them when they run in parallel.
     */
    private function createSelector(UserInterface $user, ?ResetPasswordRequest $latestRequest): string
    {
        if (0 >= $this->throttleLimit) {
            return bin2hex(random_bytes(16));
        }

        return substr(hash('sha256', $this->signatureHasher->computeSignatureHash($user, 0, ['previous' => $latestRequest->selector ?? ''])), 0, 32);
    }

    private function getRetryAfter(ResetPasswordRequest $request): int
    {
        return min($request->requestedAt + $this->throttleLimit, $request->expiresAt + 1);
    }
}
