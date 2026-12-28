<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\ResetPassword\Exception;

use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\Security\Core\Exception\RuntimeException;

/**
 * Thrown when a user asks for a reset password token too soon after the previous one.
 *
 * Only existing users can be throttled: catch this exception and answer as usual, or the response tells that the account exists.
 */
#[WithHttpStatus(429)]
class TooManyResetPasswordRequestsException extends RuntimeException
{
    public function __construct(
        private \DateTimeImmutable $retryAfter,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(\sprintf('The user already asked for a reset password token, another one can be created after "%s".', $retryAfter->format(\DATE_ATOM)), 0, $previous);
    }

    public function getRetryAfter(): \DateTimeImmutable
    {
        return $this->retryAfter;
    }

    /**
     * Returns the message to show to the user, to be translated with the "security" domain.
     *
     * Showing it reveals that the account exists, so keep it for pages where this is not a secret, such as the profile of a logged-in user.
     */
    public function getMessageKey(): string
    {
        return 'A password reset link has already been requested, please check your email or try again later.';
    }
}
