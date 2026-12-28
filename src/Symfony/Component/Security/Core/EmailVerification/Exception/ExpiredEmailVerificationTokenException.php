<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\EmailVerification\Exception;

/**
 * Thrown when an email verification token was valid, but is used too late.
 */
class ExpiredEmailVerificationTokenException extends InvalidEmailVerificationTokenException
{
    public function getMessageKey(): string
    {
        return 'Email verification link has expired.';
    }
}
